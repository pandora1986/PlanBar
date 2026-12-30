<?php
declare(strict_types=1);

/** Frei definierbare Formularfelder einer Aktion: Darstellung, Prüfung, Textausgabe. */
final class Fields
{
    public const TYPES = [
        'text' => 'Textzeile',
        'textarea' => 'Mehrzeiliger Text',
        'email' => 'E-Mail-Adresse',
        'tel' => 'Telefonnummer',
        'number' => 'Zahl',
        'date' => 'Datum',
        'select' => 'Auswahlliste',
        'options' => 'Optionen (eine wählbar)',
        'multiple' => 'Mehrfachauswahl',
        'checkbox' => 'Bestätigung (Häkchen)',
        'note' => 'Nur Hinweistext',
    ];

    public const WITH_OPTIONS = ['select', 'options', 'multiple'];

    public const STEPS = [
        'questions' => 'Vor der Terminauswahl',
        'data' => 'Nach der Terminauswahl',
    ];

    /** @return list<array> */
    public static function forEventType(int $eventTypeId): array
    {
        return Db::all('SELECT * FROM fields WHERE event_type_id = ? ORDER BY sort_order, id', [$eventTypeId]);
    }

    /** @return list<string> */
    public static function options(array $field): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $field['options'])), fn ($o) => $o !== ''));
    }

    /** Eingabe normalisieren: string oder Liste (mehrfach). */
    public static function value(array $field, mixed $raw): string|array
    {
        if ($field['type'] === 'multiple') {
            $list = is_array($raw) ? $raw : [];
            $allowed = self::options($field);
            return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $list), fn ($v) => in_array($v, $allowed, true)));
        }
        if (is_array($raw)) {
            return '';
        }
        $value = trim(str_replace("\r\n", "\n", (string) $raw));
        if ($field['type'] !== 'textarea') {
            $value = preg_replace('/\s+/u', ' ', $value);
        }
        return mb_substr($value, 0, $field['type'] === 'textarea' ? 4000 : 300);
    }

    /** @return array<int, string|array> Feld-ID → Wert */
    public static function values(array $fields, array $input): array
    {
        $values = [];
        foreach ($fields as $f) {
            if ($f['type'] !== 'note') {
                $values[(int) $f['id']] = self::value($f, $input[$f['id']] ?? null);
            }
        }
        return $values;
    }

    public static function validate(array $field, string|array $value): ?string
    {
        $empty = $value === '' || $value === [];
        if ($field['type'] === 'note') {
            return null;
        }
        if ($empty) {
            if ((int) $field['required'] === 1) {
                return in_array($field['type'], ['checkbox', 'select', 'options', 'multiple'], true)
                    ? 'Bitte treffen Sie eine Auswahl.' : 'Bitte ausfüllen.';
            }
            return null;
        }
        return match ($field['type']) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) ? null : 'Bitte eine gültige E-Mail-Adresse angeben.',
            'tel' => preg_match('/^[+()\d\s\/.-]{5,30}$/', $value) ? null : 'Bitte eine gültige Telefonnummer angeben.',
            'number' => is_numeric(str_replace(',', '.', $value)) ? null : 'Bitte eine Zahl angeben.',
            'date' => DateTimeImmutable::createFromFormat('!Y-m-d', $value) ? null : 'Bitte ein gültiges Datum angeben.',
            'select', 'options' => in_array($value, self::options($field), true) ? null : 'Bitte eine der Möglichkeiten wählen.',
            'checkbox' => $value === 'yes' ? null : 'Bitte bestätigen.',
            default => null,
        };
    }

    /** @return array<int,string> Feld-ID → Fehlermeldung */
    public static function errors(array $fields, array $values): array
    {
        $errors = [];
        foreach ($fields as $f) {
            $message = self::validate($f, $values[(int) $f['id']] ?? '');
            if ($message !== null) {
                $errors[(int) $f['id']] = $message;
            }
        }
        return $errors;
    }

    public static function text(array $field, string|array $value): string
    {
        if (is_array($value)) {
            return implode(', ', $value);
        }
        return match ($field['type']) {
            'checkbox' => $value === 'yes' ? 'Ja' : 'Nein',
            'date' => $value !== '' ? date_de($value) : '',
            default => $value,
        };
    }

    /** Angaben für Speicherung/Mail: Liste [Bezeichnung, Text], ohne Hinweisfelder und leere optionale Felder. */
    public static function answers(array $fields, array $values): array
    {
        $list = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'note') {
                continue;
            }
            $text = self::text($f, $values[(int) $f['id']] ?? '');
            if ($text !== '' || (int) $f['required'] === 1) {
                $list[] = [$f['label'], $text];
            }
        }
        return $list;
    }

    public static function html(array $field, string|array $value, ?string $errors): string
    {
        // Feste Felder (Name, E-Mail) übergeben einen eigenen Feldnamen
        $id = isset($field['name']) ? 'field-' . $field['name'] : 'answer-' . (int) $field['id'];
        $name = $field['name'] ?? 'answers[' . (int) $field['id'] . ']';
        $required = (int) $field['required'] === 1;
        $asterisk = $required ? ' <span class="required" aria-hidden="true">*</span>' : '';
        $req = $required ? ' required' : '';
        $aria = $errors ? ' aria-invalid="true" aria-describedby="' . $id . '-error"' : '';
        $note = trim((string) $field['note']) !== '' ? '<div class="field-hint">' . paragraph((string) $field['note']) . '</div>' : '';
        $errorsHtml = $errors ? '<p class="field-error" id="' . $id . '-error">' . e($errors) . '</p>' : '';
        $label = e($field['label']);
        $class = 'field field-' . e($field['type']) . ($errors ? ' has-error' : '');

        switch ($field['type']) {
            case 'note':
                return '<div class="field field-notice"><strong>' . $label . '</strong>' . $note . '</div>';

            case 'textarea':
                $control = '<textarea id="' . $id . '" name="' . $name . '" rows="4"' . $req . $aria . '>' . e($value) . '</textarea>';
                break;

            case 'select':
                $control = '<select id="' . $id . '" name="' . $name . '"' . $req . $aria . '><option value="">Bitte wählen …</option>';
                foreach (self::options($field) as $o) {
                    $control .= '<option' . ($o === $value ? ' selected' : '') . '>' . e($o) . '</option>';
                }
                $control .= '</select>';
                break;

            case 'options':
            case 'multiple':
                $multi = $field['type'] === 'multiple';
                $html = '<fieldset class="' . $class . '"' . $aria . '><legend>' . $label . $asterisk . '</legend>' . $note . '<div class="choice">';
                foreach (self::options($field) as $i => $o) {
                    $to = $multi ? in_array($o, (array) $value, true) : $o === $value;
                    $html .= '<label class="choice-option"><input type="' . ($multi ? 'checkbox' : 'radio') . '" name="' . $name . ($multi ? '[]' : '')
                        . '" value="' . e($o) . '"' . ($to ? ' checked' : '') . ($required && !$multi && $i === 0 ? ' required' : '') . '> <span>' . e($o) . '</span></label>';
                }
                return $html . '</div>' . $errorsHtml . '</fieldset>';

            case 'checkbox':
                return '<div class="' . $class . '"><label class="choice-option single"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="yes"'
                    . ($value === 'yes' ? ' checked' : '') . $req . $aria . '> <span>' . $label . $asterisk . '</span></label>' . $note . $errorsHtml . '</div>';

            default:
                $type = ['email' => 'email', 'tel' => 'tel', 'number' => 'text', 'date' => 'date'][$field['type']] ?? 'text';
                $extra = match ($field['type']) {
                    'email' => ' autocomplete="email"',
                    'tel' => ' autocomplete="tel"',
                    'number' => ' inputmode="decimal"',
                    default => isset($field['autocomplete']) ? ' autocomplete="' . e($field['autocomplete']) . '"' : '',
                };
                $control = '<input type="' . $type . '" id="' . $id . '" name="' . $name . '" value="' . e($value) . '"' . $req . $aria . $extra . '>';
        }
        return '<div class="' . $class . '"><label for="' . $id . '">' . $label . $asterisk . '</label>' . $note . $control . $errorsHtml . '</div>';
    }

    /** Werte als versteckte Felder weitergeben (Zustand zwischen den Schritten). */
    public static function hidden(array $fields, array $values): string
    {
        $html = '';
        foreach ($fields as $f) {
            $given = $values[(int) $f['id']] ?? '';
            if (is_array($given)) {
                foreach ($given as $v) {
                    $html .= '<input type="hidden" name="answers[' . (int) $f['id'] . '][]" value="' . e($v) . '">';
                }
            } elseif ($given !== '') {
                $html .= '<input type="hidden" name="answers[' . (int) $f['id'] . ']" value="' . e($given) . '">';
            }
        }
        return $html;
    }
}
