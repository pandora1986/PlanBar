#!/usr/bin/env bash
# Deploy von PlanBar als Docker-Container auf den Hetzner-VPS.
#
# Läuft auf einem Rechner mit SSH-Schlüssel für den VPS und einem Checkout dieses Repos.
# Einstellungen: deploy/hetzner.sh (Vorlage: deploy/hetzner.example.sh).
#
#   deploy/hetzner-deploy.sh setup           Verzeichnis anlegen, .env-Vorlage mit Schlüssel hochladen, Proxy-Netz prüfen
#   deploy/hetzner-deploy.sh                 Stand aus DEPLOY_REF (Standard origin/main) ausliefern
#   deploy/hetzner-deploy.sh rollback        vorherigen Stand wiederherstellen
#   deploy/hetzner-deploy.sh restart         Container neu erstellen, z. B. nach Änderungen an der .env
#   deploy/hetzner-deploy.sh admin-password  Admin-Passwort setzen (Hash in die .env, Neustart, Prüfung)
#   deploy/hetzner-deploy.sh status          Container, Revision und Health anzeigen
#   deploy/hetzner-deploy.sh migrate-v1 [alter Ordner]
#                                            Einmalig: Umzug einer Installation aus PlanBar 1 (Container „terminbuchung“,
#                                            Standard /root/terminbuchung) nach VPS_DIR. Sichert die Datenbank, stoppt den
#                                            alten Container, kopiert das Daten-Volume und übersetzt die .env (TB_… → PB_…).
#                                            Alter Ordner, Container und Volume bleiben als Rückweg erhalten.
#
# Vor jedem Deploy wird die SQLite-Datenbank nach <VPS_DIR>/backups/ gesichert (14 Stück bleiben).
# Die .env (Einstellungen, Zugangsdaten) und das Daten-Volume werden vom Deploy nie angefasst.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
SETTINGS="$SCRIPT_DIR/hetzner.sh"

if [ ! -f "$SETTINGS" ]; then
    echo "Fehlt: $SETTINGS" >&2
    echo "Einmalig anlegen: cp deploy/hetzner.example.sh deploy/hetzner.sh und anpassen." >&2
    exit 1
fi
# shellcheck source=/dev/null
source "$SETTINGS"
: "${VPS_SSH:?VPS_SSH fehlt in deploy/hetzner.sh}"
: "${VPS_DIR:?VPS_DIR fehlt in deploy/hetzner.sh}"
DEPLOY_REF="${DEPLOY_REF:-origin/main}"

remote() { ssh -o BatchMode=yes "$VPS_SSH" bash -s -- "$VPS_DIR" "$@"; }

confirm() {
    read -r -p "$1 [j/N] " answer
    case "$answer" in j|J|ja|Ja) ;; *) echo "Abgebrochen."; exit 1 ;; esac
}

# Gemeinsame Hilfen auf dem VPS ($1 = Zielverzeichnis)
REMOTE_HEAD='
set -euo pipefail
DIR="$1"; shift
compose() { docker compose -p planbar --project-directory "$DIR" -f "$DIR/app/deploy/docker-compose.yml" "$@"; }
wait_healthy() {
    for _ in $(seq 1 60); do
        s=$(docker inspect -f "{{.State.Health.Status}}" planbar 2>/dev/null || echo fehlt)
        [ "$s" = healthy ] && { echo "Container ist gesund."; return 0; }
        sleep 2
    done
    echo "Container wird nicht gesund (Status: $s). Log:" >&2
    docker logs --tail 40 planbar >&2 || true
    return 1
}
'

command="${1:-deploy}"
case "$command" in
setup)
    remote <<REMOTE
$REMOTE_HEAD
mkdir -p "\$DIR/backups"
. "\$DIR/.env" 2>/dev/null || true
network="\${PROXY_NETWORK:-proxy}"
if docker network inspect "\$network" >/dev/null 2>&1; then
    echo "Proxy-Netz \$network vorhanden."
else
    echo "WARNUNG: Docker-Netz \$network fehlt. Name des Netzes vom nginx Proxy Manager in \$DIR/.env als PROXY_NETWORK=… eintragen." >&2
    docker network ls >&2
fi
if [ -e "\$DIR/.env" ]; then
    echo ".env ist bereits vorhanden, bleibt unverändert."
else
    echo "Noch keine .env – Vorlage wird angelegt."
fi
REMOTE
    if ! ssh -o BatchMode=yes "$VPS_SSH" test -e "$VPS_DIR/.env"; then
        # Vorlage hochladen und den Schlüssel gleich auf dem VPS erzeugen (verlässt den Server nicht)
        git -C "$REPO_DIR" show "$DEPLOY_REF:deploy/env.example" | ssh -o BatchMode=yes "$VPS_SSH" \
            "umask 077; cat > '$VPS_DIR/.env' && sed -i \"s|^PB_SECRET_KEY=\$|PB_SECRET_KEY=\$(openssl rand -base64 32)|\" '$VPS_DIR/.env'"
        echo
        echo "Jetzt auf dem VPS $VPS_DIR/.env ausfüllen (PB_BASE_URL, SMTP). PB_SECRET_KEY ist schon gesetzt."
        echo "Im Container gibt es kein mail(): Mails gehen nur per SMTP raus."
    fi
    ;;

deploy)
    case "$DEPLOY_REF" in origin/*) git -C "$REPO_DIR" fetch -q origin ;; esac
    rev=$(git -C "$REPO_DIR" rev-parse --short "$DEPLOY_REF")
    echo "Ziel:  $VPS_SSH:$VPS_DIR"
    echo "Stand: $DEPLOY_REF ($rev) – $(git -C "$REPO_DIR" log -1 --format=%s "$DEPLOY_REF")"
    confirm "Jetzt ausliefern?"

    ssh -o BatchMode=yes "$VPS_SSH" test -e "$VPS_DIR/.env" \
        || { echo "Auf dem VPS fehlt $VPS_DIR/.env. Zuerst: deploy/hetzner-deploy.sh setup (oder migrate-v1)" >&2; exit 1; }

    echo "Code hochladen …"
    git -C "$REPO_DIR" archive --format=tar "$DEPLOY_REF" \
        | ssh -o BatchMode=yes "$VPS_SSH" "rm -rf '$VPS_DIR/app.new' && mkdir -p '$VPS_DIR/app.new' && tar -x -C '$VPS_DIR/app.new' && echo '$rev' > '$VPS_DIR/app.new/REVISION'"

    remote <<REMOTE
$REMOTE_HEAD
if docker ps -q -f name=^planbar\$ | grep -q .; then
    file="planbar-\$(date +%Y%m%d-%H%M%S).sqlite"
    if docker exec -u www-data planbar php bin/backup.php /tmp/backup.sqlite; then
        docker cp planbar:/tmp/backup.sqlite "\$DIR/backups/\$file" && docker exec planbar rm -f /tmp/backup.sqlite
        chmod 600 "\$DIR/backups/\$file"
        echo "Datenbank gesichert: backups/\$file"
    fi
    ls -1t "\$DIR"/backups/planbar-*.sqlite 2>/dev/null | tail -n +15 | xargs -r rm -f
fi
rm -rf "\$DIR/app.old"
[ -d "\$DIR/app" ] && mv "\$DIR/app" "\$DIR/app.old"
mv "\$DIR/app.new" "\$DIR/app"
compose up -d --build --remove-orphans
wait_healthy
docker image prune -f >/dev/null
echo "Ausgeliefert: \$(cat "\$DIR/app/REVISION")"
REMOTE
    ;;

rollback)
    confirm "Vorherigen Stand wiederherstellen? Die Datenbank bleibt, wie sie ist."
    remote <<REMOTE
$REMOTE_HEAD
[ -d "\$DIR/app.old" ] || { echo "Kein vorheriger Stand vorhanden." >&2; exit 1; }
rm -rf "\$DIR/app.new"
mv "\$DIR/app" "\$DIR/app.new"
mv "\$DIR/app.old" "\$DIR/app"
mv "\$DIR/app.new" "\$DIR/app.old"
compose up -d --build --remove-orphans
wait_healthy
echo "Zurück auf: \$(cat "\$DIR/app/REVISION")"
REMOTE
    ;;

restart)
    remote <<REMOTE
$REMOTE_HEAD
compose up -d --force-recreate
wait_healthy
REMOTE
    ;;

admin-password)
    # Passwort zweimal verdeckt abfragen; es geht nur über die SSH-Verbindung (stdin), nie über eine Befehlszeile.
    IFS= read -r -s -p "Neues Admin-Passwort: " pw1; echo
    IFS= read -r -s -p "Noch einmal: " pw2; echo
    [ "$pw1" = "$pw2" ] || { echo "Die beiden Eingaben stimmen nicht überein. Nichts geändert." >&2; exit 1; }
    [ "${#pw1}" -ge 10 ] || { echo "Bitte mindestens 10 Zeichen verwenden. Nichts geändert." >&2; exit 1; }
    hash=$(printf '%s' "$pw1" | ssh -o BatchMode=yes "$VPS_SSH" \
        "docker exec -i planbar php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'")
    case "$hash" in '$2y$'*) ;; *) echo "Hash konnte nicht erzeugt werden (läuft der Container?). Nichts geändert." >&2; exit 1 ;; esac
    # Hash per stdin übergeben, damit die $-Zeichen nirgends von einer Shell ersetzt werden
    printf '%s\n' "$hash" | ssh -o BatchMode=yes "$VPS_SSH" "cd '$VPS_DIR' && IFS= read -r h && [ \${#h} -eq 60 ] && \
        if grep -q '^PB_ADMIN_PASSWORD_HASH=' .env; then sed -i \"s|^PB_ADMIN_PASSWORD_HASH=.*|PB_ADMIN_PASSWORD_HASH='\$h'|\" .env; \
        else printf \"PB_ADMIN_PASSWORD_HASH='%s'\\n\" \"\$h\" >> .env; fi"
    echo "Hash in die .env geschrieben, Container wird neu gestartet …"
    remote <<REMOTE
$REMOTE_HEAD
compose up -d --force-recreate >/dev/null 2>&1
wait_healthy
REMOTE
    result=$(printf '%s' "$pw1" | ssh -o BatchMode=yes "$VPS_SSH" \
        "docker exec -i planbar php -r 'echo password_verify(stream_get_contents(STDIN), (string) getenv(\"PB_ADMIN_PASSWORD_HASH\")) ? \"ok\" : \"falsch\";'")
    if [ "$result" = ok ]; then
        echo "Geprüft: Das neue Passwort passt. Anmeldung unter /admin/ mit Benutzer \"${ADMIN_USER:-admin}\"."
    else
        echo "FEHLER: Das Passwort passt nach dem Neustart nicht zum Hash im Container." >&2; exit 1
    fi
    ;;

status)
    remote <<REMOTE
$REMOTE_HEAD
echo "Revision: \$(cat "\$DIR/app/REVISION" 2>/dev/null || echo unbekannt)"
docker ps -a -f name=^planbar\$ --format "{{.Names}}  {{.Status}}  {{.Image}}"
ls -1t "\$DIR"/backups/ 2>/dev/null | head -3 | sed "s/^/Backup: /"
REMOTE
    ;;

migrate-v1)
    old_dir="${2:-/root/terminbuchung}"
    echo "Umzug: $VPS_SSH:$old_dir (Container terminbuchung) → $VPS_DIR (Container planbar)"
    echo "Der alte Container wird gestoppt; bis der neue läuft, ist die Buchung nicht erreichbar."
    confirm "Jetzt umziehen?"
    remote "$old_dir" <<'REMOTE'
set -euo pipefail
DIR="$1"; OLD="$2"
[ -f "$OLD/.env" ] || { echo "Keine alte Installation unter $OLD gefunden." >&2; exit 1; }
[ ! -e "$DIR/.env" ] || { echo "$DIR/.env gibt es schon. Umzug abgebrochen, nichts geändert." >&2; exit 1; }
docker volume inspect terminbuchung-daten >/dev/null

# 1. Datenbank sichern, solange der alte Container läuft
mkdir -p "$DIR/backups"
if docker ps -q -f name=^terminbuchung$ | grep -q .; then
    file="termine-umzug-$(date +%Y%m%d-%H%M%S).sqlite"
    docker exec -u www-data terminbuchung php bin/backup.php /tmp/backup.sqlite
    docker cp terminbuchung:/tmp/backup.sqlite "$DIR/backups/$file" && docker exec terminbuchung rm -f /tmp/backup.sqlite
    chmod 600 "$DIR/backups/$file"
    echo "Datenbank gesichert: $DIR/backups/$file"
fi
cp -a "$OLD"/backups/. "$DIR/backups/" 2>/dev/null || true

# 2. Alten Container stoppen (bleibt erhalten, startet wegen unless-stopped nicht von selbst)
docker stop terminbuchung >/dev/null 2>&1 || true

# 3. Daten-Volume kopieren; das alte bleibt unverändert
docker volume create planbar-data >/dev/null
docker run --rm --entrypoint sh -v terminbuchung-daten:/from:ro -v planbar-data:/to terminbuchung:latest \
    -c 'cp -a /from/. /to/ && ls -l /to'

# 4. .env übersetzen (nur Namen, Werte bleiben)
umask 077
sed -E \
    -e 's/^TB_BASIS_URL=/PB_BASE_URL=/' -e 's/^TB_VERTRAUTE_HOSTS=/PB_TRUSTED_HOSTS=/' -e 's/^TB_ZEITZONE=/PB_TIMEZONE=/' \
    -e 's/^TB_ANDERE_AKTIONEN_SPERREN=/PB_BLOCK_OTHER_EVENT_TYPES=/' -e 's/^TB_ADMIN_BENUTZER=/PB_ADMIN_USER=/' \
    -e 's/^TB_ADMIN_PASSWORT_HASH=/PB_ADMIN_PASSWORD_HASH=/' -e 's/^TB_SCHLUESSEL=/PB_SECRET_KEY=/' \
    -e 's/^TB_MAIL_TESTMODUS=/PB_MAIL_TEST_MODE=/' -e 's/^TB_MAIL_ABSENDER_NAME=/PB_MAIL_SENDER_NAME=/' -e 's/^TB_MAIL_ABSENDER=/PB_MAIL_SENDER=/' \
    -e 's/^TB_SMTP_HOST=/PB_SMTP_HOST=/' -e 's/^TB_SMTP_PORT=/PB_SMTP_PORT=/' -e 's/^TB_SMTP_SICHERHEIT=keine$/PB_SMTP_SECURITY=none/' \
    -e 's/^TB_SMTP_SICHERHEIT=/PB_SMTP_SECURITY=/' -e 's/^TB_SMTP_BENUTZER=/PB_SMTP_USER=/' -e 's/^TB_SMTP_PASSWORT=/PB_SMTP_PASSWORD=/' \
    -e 's/^TB_EINBETTEN_ERLAUBT=/PB_EMBED_ALLOWED=/' -e 's/^TB_CALDAV_BENUTZER=/PB_CALDAV_USER=/' -e 's/^TB_CALDAV_PASSWORT=/PB_CALDAV_PASSWORD=/' \
    -e 's/^TB_FIRMA=/PB_COMPANY=/' -e 's/^TB_LOGO_URL=/PB_LOGO_URL=/' -e 's/^TB_FARBE=/PB_COLOR=/' -e 's/^TB_KONTAKT_HINWEIS=/PB_CONTACT_NOTE=/' \
    -e 's/^TB_FUSSZEILE=/PB_FOOTER=/' -e 's/^TB_IMPRESSUM_URL=/PB_IMPRINT_URL=/' -e 's/^TB_DATENSCHUTZ_URL=/PB_PRIVACY_URL=/' \
    -e 's/^TB_UEBERSICHT=/PB_OVERVIEW=/' -e 's/^TB_PORT=/PB_PORT=/' -e 's/^PROXY_NETZ=/PROXY_NETWORK=/' \
    "$OLD/.env" > "$DIR/.env"
if grep -q '^TB_' "$DIR/.env"; then
    echo "WARNUNG: Diese Einträge kennt der Umzug nicht, bitte von Hand prüfen:" >&2
    grep '^TB_' "$DIR/.env" | cut -d= -f1 >&2
fi
echo "Einstellungen übernommen: $(grep -c '^PB_' "$DIR/.env") Einträge in $DIR/.env"
echo "Rückweg: docker start terminbuchung (alter Ordner, Container und Volume sind unverändert)."
REMOTE
    echo
    echo "Weiter mit: deploy/hetzner-deploy.sh (liefert PlanBar nach $VPS_DIR aus)."
    echo "Danach im Reverse Proxy das Weiterleitungsziel von „terminbuchung“ auf „planbar“ (Port 80) umstellen."
    ;;

*)
    echo "Unbekannter Befehl: $command (setup | deploy | rollback | restart | admin-password | status | migrate-v1)" >&2
    exit 1
    ;;
esac
