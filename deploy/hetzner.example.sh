# Vorlage für deploy/hetzner.sh (nicht im Repo, steht in .gitignore):
#   cp deploy/hetzner.example.sh deploy/hetzner.sh
# Enthält keine Passwörter: Die Anmeldung am VPS läuft über den eigenen SSH-Schlüssel.

# SSH-Ziel des Servers: Host-Eintrag aus ~/.ssh/config oder user@host
VPS_SSH="root@server.example.de"

# Verzeichnis auf dem VPS. Darin: app/ (Code), .env (Einstellungen), backups/
VPS_DIR="/root/planbar"

# Welcher Stand ausgeliefert wird. Ist das Git-Remote nicht erreichbar: "main" (lokaler Stand) eintragen
DEPLOY_REF="origin/main"
