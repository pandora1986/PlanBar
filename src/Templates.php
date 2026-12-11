<?php
declare(strict_types=1);

/**
 * Design-Vorlagen für die öffentlichen Buchungsseiten.
 * Der Administrator legt Vorlagen an (Farben, Schrift, Kopfbereich, Logo …),
 * Mitarbeiter wählen je Aktion eine Vorlage aus. Ohne Vorlage gelten die globalen Einstellungen.
 */
final class Templates
{
    /** Schlüssel => [Bezeichnung, Schrift für Text, Schrift für Überschriften, Stärke der Überschriften] */
    public const FONTS = [
        'system' => ['Systemschrift (wie bisher)', '', '', 0],
        'montserrat' => ['Montserrat + Open Sans (modern)', "'Open Sans', Arial, sans-serif", "'Montserrat', Arial, sans-serif", 500],
        'hanken' => ['Hanken Grotesk (sachlich)', "'Hanken Grotesk', Arial, sans-serif", "'Hanken Grotesk', Arial, sans-serif", 700],
        'serif' => ['Georgia (klassisch, mit Serifen)', 'Georgia, "Times New Roman", serif', 'Georgia, "Times New Roman", serif', 600],
    ];

    public const HEADER_STYLES = [
        'plain' => 'Schlicht (Logo bzw. Firmenname ohne Hintergrund)',
        'bar' => 'Farbiger Balken über die ganze Breite',
    ];

    /** Felder mit Standardwerten (entsprechen dem bisherigen Aussehen) */
    public const DEFAULTS = [
        'name' => '',
        'description' => '',
        'accent' => '#1f6f8b',
        'accent2' => '#1f6f8b',
        'heading' => '#1d2430',
        'text' => '#1d2430',
        'background' => '#f3f5f8',
        'surface' => '#ffffff',
        'header_style' => 'plain',
        'header_background' => '#ffffff',
        'header_text' => '#1d2430',
        'font' => 'system',
        'radius' => 10,
        'button_uppercase' => 0,
        'decor_bar' => 0,
        'company' => '',
        'logo_url' => '',
        'css' => '',
    ];

    public const COLORS = [
        'accent' => ['Hauptfarbe', 'Knöpfe, Links, ausgewählte Termine.'],
        'accent2' => ['Zweitfarbe', 'Knöpfe beim Darüberfahren und Zierleiste. Gleich der Hauptfarbe = nur eine Farbe.'],
        'heading' => ['Überschriften', ''],
        'text' => ['Text', ''],
        'background' => ['Seitenhintergrund', 'Hintergrund hinter der Inhaltskarte.'],
        'surface' => ['Inhaltskarte', 'Hintergrund der Karte mit dem Buchungsformular. Meist Weiß.'],
    ];

    private static ?array $active = null;

    /** Vorlage für die aktuelle Seite festlegen (null = globale Einstellungen). */
    public static function apply(?array $template): void
    {
        self::$active = $template;
    }

    public static function active(): ?array
    {
        return self::$active;
    }

    /** Vorlage einer Aktion verwenden, falls eine gewählt ist und noch existiert. */
    public static function forEventType(array $eventType): void
    {
        $id = (int) ($eventType['template_id'] ?? 0);
        self::apply($id > 0 ? self::find($id) : null);
    }

    public static function find(int $id): ?array
    {
        $z = Db::one('SELECT * FROM templates WHERE id = ?', [$id]);
        return $z ? self::fromRow($z) : null;
    }

    /** @return list<array> alle Vorlagen, nach Name sortiert, jeweils mit id */
    public static function all(): array
    {
        return array_map([self::class, 'fromRow'], Db::all('SELECT * FROM templates ORDER BY name COLLATE NOCASE'));
    }

    public static function fromRow(array $z): array
    {
        $data = json_decode((string) $z['data'], true);
        [$v] = self::normalize(is_array($data) ? $data : []);
        $v['name'] = (string) $z['name'];
        $v['id'] = (int) $z['id'];
        return $v;
    }

    /** Für die Datenbank: [name, daten-JSON] */
    public static function toRow(array $v): array
    {
        $data = array_diff_key($v, ['id' => 1, 'name' => 1]);
        return ['name' => $v['name'], 'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * Eingaben prüfen und auf gültige Werte bringen.
     * @return array{0:array,1:list<string>} [Werte, Fehlermeldungen]
     */
    public static function normalize(array $input): array
    {
        $v = self::DEFAULTS;
        $errors = [];
        foreach (['name', 'description', 'company', 'logo_url'] as $k) {
            $v[$k] = trim(str_replace("\r\n", "\n", (string) ($input[$k] ?? '')));
        }
        $v['name'] = mb_substr($v['name'], 0, 80);
        foreach (['accent', 'accent2', 'heading', 'text', 'background', 'surface', 'header_background', 'header_text'] as $k) {
            $f = strtolower(trim((string) ($input[$k] ?? '')));
            $v[$k] = preg_match('/^#[0-9a-f]{6}$/', $f) ? $f : self::DEFAULTS[$k];
        }
        $v['header_style'] = isset(self::HEADER_STYLES[$input['header_style'] ?? '']) ? (string) $input['header_style'] : 'plain';
        $v['font'] = isset(self::FONTS[$input['font'] ?? '']) ? (string) $input['font'] : 'system';
        $v['radius'] = max(0, min(24, (int) ($input['radius'] ?? self::DEFAULTS['radius'])));
        $v['button_uppercase'] = !empty($input['button_uppercase']) ? 1 : 0;
        $v['decor_bar'] = !empty($input['decor_bar']) ? 1 : 0;
        if ($v['logo_url'] !== '' && !preg_match('~^https?://\S+$~', $v['logo_url'])) {
            $errors[] = 'Logo-Adresse: bitte eine vollständige Adresse mit https:// angeben.';
            $v['logo_url'] = '';
        }
        // Eigenes CSS darf den <style>-Block nicht verlassen
        $v['css'] = str_replace('<', '', trim(str_replace("\r\n", "\n", (string) ($input['css'] ?? ''))));
        if ($v['name'] === '') {
            $errors[] = 'Bitte einen Namen für die Vorlage angeben.';
        }
        return [$v, $errors];
    }

    /** CSS für eine Vorlage (Inhalt eines <style>-Blocks). */
    public static function css(array $v): string
    {
        [, $font, $fontHeader, $headingWeight] = self::FONTS[$v['font']] ?? self::FONTS['system'];
        $small = (int) round($v['radius'] * 0.7);
        $css = '';
        if ($v['font'] === 'montserrat') {
            foreach ([['Montserrat', 500], ['Montserrat', 600], ['Open Sans', 400], ['Open Sans', 600]] as [$family, $weight]) {
                $file = str_replace(' ', '', $family) . '-' . $weight . '.woff';
                $css .= "@font-face{font-family:'$family';font-weight:$weight;font-display:swap;src:url(" . asset('fonts/' . $file) . ") format('woff')}";
            }
        }
        if ($v['font'] === 'hanken') {
            // Variable Schrift: eine Datei für alle Stärken
            $css .= "@font-face{font-family:'Hanken Grotesk';font-weight:100 900;font-display:swap;src:url(" . asset('fonts/HankenGrotesk.woff2') . ") format('woff2')}";
        }
        $css .= ':root{--akzent:' . $v['accent'] . ';--akzent2:' . $v['accent2'] . ';--text:' . $v['text'] . ';--ueberschrift:' . $v['heading']
            . ';--grund:' . $v['background'] . ';--flaeche:' . $v['surface'] . ';--radius:' . $v['radius'] . 'px;--radius-klein:' . $small . 'px'
            . ';--kopf-grund:' . $v['header_background'] . ';--kopf-text:' . $v['header_text'] . '}';
        if ($font !== '') {
            $css .= 'body{font-family:' . $font . '}';
        }
        if ($fontHeader !== '') {
            $css .= 'h1,h2,.kopf .firma,.knopf,.slot,.schritte{font-family:' . $fontHeader . '}h1,h2{font-weight:' . $headingWeight . '}';
        }
        $css .= 'h1,h2{color:var(--ueberschrift)}'
            . '.knopf,.slot,.tag-knopf,.kalender,.wahl-option,.meldung,.gewaehlt,.feld-hinweistext,input,select,textarea{border-radius:var(--radius-klein)}'
            . '.knopf.primaer:hover{background:var(--akzent2);border-color:var(--akzent2);filter:none}'
            . '.knopf:hover{border-color:var(--akzent2);color:var(--akzent2)}';
        if ($v['header_style'] === 'bar') {
            // Balken über die volle Fensterbreite, obwohl der Kopf im schmalen Rahmen sitzt
            $css .= '.rahmen{padding-top:0}.kopf{background:var(--kopf-grund);color:var(--kopf-text);padding:14px 0;margin-bottom:24px;'
                . 'box-shadow:0 0 0 100vmax var(--kopf-grund);clip-path:inset(0 -100vmax)}.kopf .firma{color:var(--kopf-text)}';
        }
        if ($v['button_uppercase']) {
            $css .= '.knopf{text-transform:uppercase;letter-spacing:.12em;font-size:.8rem;padding:.85rem 1.4rem}.knopf.klein{font-size:.72rem}';
        }
        if ($v['decor_bar']) {
            $css .= '.karte h1::after{content:"";display:block;width:102px;height:3px;margin-top:14px;'
                . 'background:linear-gradient(90deg,var(--akzent) 0 48px,transparent 48px 54px,var(--akzent2) 54px 102px)}';
        }
        if ($v['css'] !== '') {
            $css .= "\n" . $v['css'];
        }
        return $css;
    }

    /** Anzahl der Aktionen je Vorlage: [template_id => Anzahl] */
    public static function usage(): array
    {
        $r = [];
        foreach (Db::all('SELECT template_id, COUNT(*) AS n FROM event_types WHERE template_id IS NOT NULL GROUP BY template_id') as $z) {
            $r[(int) $z['template_id']] = (int) $z['n'];
        }
        return $r;
    }

    /** Mitgelieferte Beispiel-Vorlagen, werden bei der Einrichtung einmalig angelegt (nur wenn noch keine Vorlage existiert). */
    public static function bundled(): array
    {
        return [
            array_replace(self::DEFAULTS, [
                'name' => 'Beispiel: Modern',
                'description' => 'Königsblau mit rotem Akzent, Montserrat-Überschriften, farbiger Kopfbalken, Knöpfe in Großbuchstaben und Zierleiste. Als Ausgangspunkt für eigene Hausfarben gedacht.',
                'accent' => '#0601a5',
                'accent2' => '#b70100',
                'heading' => '#1e1e28',
                'text' => '#34343f',
                'background' => '#f4f4f7',
                'surface' => '#ffffff',
                'header_style' => 'bar',
                'header_background' => '#ffffff',
                'header_text' => '#1e1e28',
                'font' => 'montserrat',
                'radius' => 6,
                'button_uppercase' => 1,
                'decor_bar' => 1,
                'css' => '.karte{border-color:#dcdce4;box-shadow:0 8px 30px rgba(20,20,40,.08)}',
            ]),
            array_replace(self::DEFAULTS, [
                'name' => 'Beispiel: Sachlich',
                'description' => 'Navy-Blau mit rotem Akzent, Hanken Grotesk, klare eckige Formen. Als Ausgangspunkt für eigene Hausfarben gedacht; Logo und Firmenname kommen aus den Einstellungen oder werden hier eingetragen.',
                'accent' => '#1c3b8e',
                'accent2' => '#b70100',
                'heading' => '#1c3b8e',
                'text' => '#2b2b2b',
                'background' => '#f7f9fb',
                'surface' => '#ffffff',
                'header_style' => 'bar',
                'header_background' => '#ffffff',
                'header_text' => '#1c3b8e',
                'font' => 'hanken',
                'radius' => 0,
                'button_uppercase' => 0,
                'decor_bar' => 0,
                'css' => '.kopf .logo{max-height:64px}.karte{border-color:#e4e9f1}.knopf{font-weight:600}.slot{border-radius:0}',
            ]),
        ];
    }
}
