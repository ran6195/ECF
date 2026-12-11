<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Models\Project;
use Ecf\Support\FieldIcons;
use Ecf\Support\FileTypes;
use Ecf\Support\GoogleFonts;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Collection;

/**
 * Validazione strict, normalizzazione, merge PATCH e serializzazione dei form
 * per l'API RESTful v1 (pensata per agenti AI e automazioni).
 *
 * A differenza dell'editor admin (che normalizza scartando silenziosamente alcuni
 * token sconosciuti), qui ogni valore non riconosciuto produce un errore 422
 * esplicito con l'elenco dei valori ammessi, così un agente AI può autocorreggersi.
 */
final class FormDefinitionService
{
    public const FIELD_TYPES = [
        'text',
        'email',
        'textarea',
        'number',
        'select',
        'radio',
        'checkbox',
        'date',
        'hidden',
        'privacy_consent',
        'time_slot',
        'file',
        'section',
        'tel',
    ];

    public const STATUSES = ['draft', 'active', 'disabled'];

    /** Tipi che richiedono almeno un'opzione selezionabile. */
    public const OPTION_FIELD_TYPES = ['select', 'radio', 'checkbox'];

    /** Token di tema accettati oltre a Form::THEME_DEFAULTS. */
    public const THEME_EXTRA_TOKENS = ['submitBg', 'googleFont'];

    public const VALIDATION_KEYS = [
        'min',
        'max',
        'minLength',
        'maxLength',
        'regex',
        'link_url',
        'link_text',
        'start_time',
        'end_time',
        'step',
        'exclude_past',
        'exclude_weekends',
        'min_field',
        'max_field',
        'auto',
        'placeholder_label',
        'icon',
        'max_files',
        'accept',
    ];

    /** Chiavi di top-level riconosciute su POST/PATCH /api/v1/forms. */
    public const ALLOWED_TOP_LEVEL_KEYS = [
        'project_id',
        'name',
        'description',
        'success_message',
        'redirect_url',
        'allowed_origins',
        'style',
        'recaptcha_enabled',
        'recaptcha_site_key',
        'recaptcha_secret_key',
        'brevo_enabled',
        'brevo_api_key',
        'brevo_list_id',
        'brevo_field_mapping',
        'notify_enabled',
        'notify_recipients',
        'notify_cc',
        'notify_bcc',
        'notify_from_name',
        'notify_from_email',
        'notify_subject',
        'notify_reply_to_field',
        'notify_body',
        'autoresponder_enabled',
        'autoresponder_email_field',
        'autoresponder_from_name',
        'autoresponder_from_email',
        'autoresponder_reply_to',
        'autoresponder_subject',
        'autoresponder_body',
        'spam_alert_enabled',
        'spam_alert_threshold',
        'spam_alert_window_minutes',
        'spam_alert_cooldown_minutes',
        'spam_alert_recipients',
        'file_retention_months',
        'status',
        'fields',
    ];

    /**
     * Valida il payload completo di un form in modalità strict (nessuno scarto silenzioso).
     * Usato sia su POST /api/v1/forms sia sul payload già fuso di PATCH /api/v1/forms/{id}.
     *
     * @param array<string, mixed> $body
     * @return array<string, string[]>
     */
    public function validateStrict(array $body): array
    {
        $errors = [];

        // Segnala chiavi di top-level sconosciute (evita typo silenziosi dell'agente AI).
        foreach (array_keys($body) as $key) {
            if (!in_array((string) $key, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                $errors[(string) $key][] = "Proprietà sconosciuta '{$key}'. Consulta GET /api/v1/schema per le proprietà ammesse.";
            }
        }

        if (trim((string) ($body['name'] ?? '')) === '') {
            $errors['name'][] = 'Il nome è obbligatorio.';
        } elseif (mb_strlen(trim((string) $body['name'])) > 190) {
            $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
        }

        if (array_key_exists('project_id', $body) && $body['project_id'] !== null && $body['project_id'] !== '') {
            $pid = $this->nullableInt($body['project_id']);
            if ($pid === null || $pid < 1 || !Project::where('id', $pid)->exists()) {
                $errors['project_id'][] = 'Il progetto selezionato (project_id) non esiste.';
            }
        }

        $status = $body['status'] ?? 'draft';
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            $errors['status'][] = 'Stato non valido. Valori ammessi: ' . implode(', ', self::STATUSES) . '.';
        }

        $redirectUrl = trim((string) ($body['redirect_url'] ?? ''));
        if ($redirectUrl !== '' && $this->normalizeUrl($redirectUrl) === null) {
            $errors['redirect_url'][] = 'URL non valida (deve iniziare con http:// o https://).';
        }

        // Origini autorizzate: se presenti e non null, devono essere un array di origini http(s) valide.
        if (array_key_exists('allowed_origins', $body) && $body['allowed_origins'] !== null) {
            if (!is_array($body['allowed_origins'])) {
                $errors['allowed_origins'][] = 'Deve essere un array di origini (es. ["https://esempio.it"]) oppure null.';
            } else {
                foreach ($body['allowed_origins'] as $idx => $origin) {
                    $clean = trim((string) $origin);
                    if ($clean === '') {
                        continue;
                    }
                    if ($this->normalizeUrl($clean) === null) {
                        $errors["allowed_origins.{$idx}"][] = "Origine non valida '{$clean}' (usa schema http:// o https://, es. https://tuosito.it).";
                    }
                }
            }
        }

        // Stile: controlla struttura, token di tema, maxWidth, align e googleFont.
        if (array_key_exists('style', $body) && $body['style'] !== null) {
            $this->validateStyleStrict($body['style'], $errors);
        }

        // Campi: devono essere un array; ciascun campo validato in strict mode.
        $incomingFields = [];
        if (array_key_exists('fields', $body)) {
            if (!is_array($body['fields'])) {
                $errors['fields'][] = 'fields deve essere un array di definizioni campo.';
            } else {
                $incomingFields = array_values($body['fields']);
                $this->validateFieldsStrict($incomingFields, $errors);
            }
        }

        // reCAPTCHA
        if (!empty($body['recaptcha_enabled'])) {
            if (trim((string) ($body['recaptcha_site_key'] ?? '')) === '') {
                $errors['recaptcha_site_key'][] = 'Site key obbligatoria quando reCAPTCHA è attivo.';
            }
            if (trim((string) ($body['recaptcha_secret_key'] ?? '')) === '') {
                $errors['recaptcha_secret_key'][] = 'Secret key obbligatoria quando reCAPTCHA è attivo.';
            }
            if ($this->normalizeOrigins($body['allowed_origins'] ?? null) === null) {
                $errors['allowed_origins'][] = 'Origini autorizzate obbligatorie quando reCAPTCHA è attivo.';
            }
        }

        // Brevo
        if (!empty($body['brevo_enabled'])) {
            if (trim((string) ($body['brevo_api_key'] ?? '')) === '') {
                $errors['brevo_api_key'][] = 'Chiave API Brevo obbligatoria quando l\'integrazione è attiva.';
            }
            if ($this->nullableInt($body['brevo_list_id'] ?? null) === null) {
                $errors['brevo_list_id'][] = 'ID lista Brevo obbligatorio quando l\'integrazione è attiva.';
            }
            $mapping = $this->normalizeBrevoMapping($body['brevo_field_mapping'] ?? null, $incomingFields);
            $emailKey = $mapping['EMAIL'] ?? null;
            if ($emailKey === null || $this->normalizeEmailFieldKey($emailKey, $incomingFields) === null) {
                $errors['brevo_field_mapping.EMAIL'][] = 'Mappa EMAIL su un campo di tipo email presente in fields.';
            }
        }

        // Notifiche email
        if (array_key_exists('notify_recipients', $body) && $body['notify_recipients'] !== null && !is_array($body['notify_recipients'])) {
            $errors['notify_recipients'][] = 'notify_recipients deve essere un array di indirizzi email.';
        } else {
            $rawRecipients = is_array($body['notify_recipients'] ?? null) ? $body['notify_recipients'] : [];
            $invalidRecipients = [];
            foreach ($rawRecipients as $r) {
                $addr = trim((string) $r);
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                    $invalidRecipients[] = $addr;
                }
            }
            if ($invalidRecipients !== []) {
                $errors['notify_recipients'][] = 'Indirizzi email non validi: ' . implode(', ', $invalidRecipients);
            } elseif (!empty($body['notify_enabled']) && $this->normalizeEmailList($rawRecipients) === null) {
                $errors['notify_recipients'][] = 'Inserisci almeno un indirizzo email destinatario valido quando notify_enabled è true.';
            }
        }

        if (!empty($body['notify_reply_to_field'])) {
            if ($this->normalizeEmailFieldKey($body['notify_reply_to_field'], $incomingFields) === null) {
                $errors['notify_reply_to_field'][] = 'notify_reply_to_field deve corrispondere alla key di un campo di tipo email presente in fields.';
            }
        }

        foreach (['notify_cc', 'notify_bcc'] as $listField) {
            if (array_key_exists($listField, $body) && $body[$listField] !== null) {
                if (!is_array($body[$listField])) {
                    $errors[$listField][] = "{$listField} deve essere un array di indirizzi email.";
                } else {
                    $invalid = [];
                    foreach ($body[$listField] as $r) {
                        $addr = trim((string) $r);
                        if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                            $invalid[] = $addr;
                        }
                    }
                    if ($invalid !== []) {
                        $errors[$listField][] = 'Indirizzi email non validi: ' . implode(', ', $invalid);
                    }
                }
            }
        }

        foreach (['notify_from_name', 'autoresponder_from_name'] as $nameField) {
            if (array_key_exists($nameField, $body) && $body[$nameField] !== null) {
                if (!is_string($body[$nameField])) {
                    $errors[$nameField][] = "{$nameField} deve essere una stringa o null.";
                } elseif (mb_strlen(trim($body[$nameField])) > 190) {
                    $errors[$nameField][] = "{$nameField} non può superare i 190 caratteri.";
                }
            }
        }

        foreach (['notify_from_email', 'autoresponder_from_email', 'autoresponder_reply_to'] as $emailField) {
            if (array_key_exists($emailField, $body) && $body[$emailField] !== null) {
                if (!is_string($body[$emailField])) {
                    $errors[$emailField][] = "{$emailField} deve essere un indirizzo email valido o null.";
                } else {
                    $val = trim($body[$emailField]);
                    if ($val !== '' && (mb_strlen($val) > 190 || filter_var($val, FILTER_VALIDATE_EMAIL) === false)) {
                        $errors[$emailField][] = "Indirizzo email non valido: '{$val}'.";
                    }
                }
            }
        }

        // Autoresponder
        if (!empty($body['autoresponder_enabled'])) {
            if ($this->normalizeEmailFieldKey($body['autoresponder_email_field'] ?? null, $incomingFields) === null) {
                $errors['autoresponder_email_field'][] = 'autoresponder_email_field deve corrispondere alla key di un campo di tipo email presente in fields.';
            }
            if (trim((string) ($body['autoresponder_body'] ?? '')) === '') {
                $errors['autoresponder_body'][] = 'autoresponder_body è obbligatorio quando autoresponder_enabled è true.';
            }
        }

        // Avvisi anti-spam (honeypot)
        if (array_key_exists('spam_alert_threshold', $body) && $body['spam_alert_threshold'] !== null) {
            if (!is_numeric($body['spam_alert_threshold']) || (int) $body['spam_alert_threshold'] < 1 || (int) $body['spam_alert_threshold'] > 1000) {
                $errors['spam_alert_threshold'][] = 'spam_alert_threshold deve essere un intero tra 1 e 1000.';
            }
        }
        if (array_key_exists('spam_alert_window_minutes', $body) && $body['spam_alert_window_minutes'] !== null) {
            if (!is_numeric($body['spam_alert_window_minutes']) || (int) $body['spam_alert_window_minutes'] < 1 || (int) $body['spam_alert_window_minutes'] > 1440) {
                $errors['spam_alert_window_minutes'][] = 'spam_alert_window_minutes deve essere un intero tra 1 e 1440.';
            }
        }
        if (array_key_exists('spam_alert_cooldown_minutes', $body) && $body['spam_alert_cooldown_minutes'] !== null) {
            if (!is_numeric($body['spam_alert_cooldown_minutes']) || (int) $body['spam_alert_cooldown_minutes'] < 1 || (int) $body['spam_alert_cooldown_minutes'] > 1440) {
                $errors['spam_alert_cooldown_minutes'][] = 'spam_alert_cooldown_minutes deve essere un intero tra 1 e 1440.';
            }
        }
        if (array_key_exists('spam_alert_recipients', $body) && $body['spam_alert_recipients'] !== null) {
            if (!is_array($body['spam_alert_recipients'])) {
                $errors['spam_alert_recipients'][] = 'spam_alert_recipients deve essere un array di indirizzi email.';
            } else {
                $invalid = [];
                foreach ($body['spam_alert_recipients'] as $r) {
                    $addr = trim((string) $r);
                    if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                        $invalid[] = $addr;
                    }
                }
                if ($invalid !== []) {
                    $errors['spam_alert_recipients'][] = 'Indirizzi email non validi: ' . implode(', ', $invalid);
                }
            }
        }

        if (array_key_exists('file_retention_months', $body) && $body['file_retention_months'] !== null) {
            $months = $body['file_retention_months'];
            if (!is_int($months) && !(is_string($months) && ctype_digit($months))) {
                $errors['file_retention_months'][] = 'file_retention_months deve essere un intero tra 1 e 120 oppure null (nessuna scadenza).';
            } elseif ((int) $months < 1 || (int) $months > 120) {
                $errors['file_retention_months'][] = 'file_retention_months deve essere un intero tra 1 e 120 oppure null (nessuna scadenza).';
            }
        }

        return $errors;
    }

    /**
     * Testo di un blocco section: solo per type=section, troncato al massimo
     * consentito, null se vuoto.
     */
    public static function normalizeContent(string $type, mixed $value): ?string
    {
        if ($type !== 'section' || !is_string($value)) {
            return null;
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));

        return $value === '' ? null : mb_substr($value, 0, FormField::CONTENT_MAX_LENGTH);
    }

    /**
     * Testo di aiuto: testo semplice su una riga logica (gli a capo diventano
     * spazi), max 500 caratteri. Non ha senso su sezioni e campi nascosti.
     */
    public static function normalizeHelp(string $type, mixed $value): ?string
    {
        if (in_array($type, ['section', 'hidden'], true) || !is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, FormField::HELP_MAX_LENGTH);
    }

    /**
     * Una sezione non raccoglie dati: required/placeholder/options/validation
     * vengono sempre azzerati, qualunque cosa arrivi dal client.
     *
     * @return array<string, mixed>
     */
    public static function sectionOverrides(string $type): array
    {
        if ($type === 'section') {
            return ['required' => false, 'placeholder' => null, 'options' => null, 'validation' => null];
        }

        // Un campo nascosto non può essere obbligatorio: il visitatore non lo vede
        // e non potrebbe correggerlo (es. utm_medium assente dall'URL).
        return $type === 'hidden' ? ['required' => false] : [];
    }

    /**
     * Periodo di conservazione dei file (mesi) oppure null = nessuna scadenza.
     */
    public static function normalizeRetentionMonths(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $n = (int) $value;

        return $n >= 1 ? min(120, $n) : null;
    }

    /**
     * Fonde un payload PATCH parziale sullo stato corrente del form esistente,
     * preservando le proprietà non inviate e i segreti (recaptcha_secret_key, brevo_api_key).
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function mergePatchPayload(Form $existing, array $patch): array
    {
        $base = [
            'project_id' => $existing->project_id !== null ? (int) $existing->project_id : null,
            'name' => $existing->name,
            'description' => $existing->description,
            'success_message' => $existing->success_message,
            'redirect_url' => $existing->redirect_url,
            'allowed_origins' => $existing->allowed_origins,
            'style' => $existing->style,
            'recaptcha_enabled' => $existing->recaptcha_enabled,
            'recaptcha_site_key' => $existing->recaptcha_site_key,
            'recaptcha_secret_key' => $existing->recaptcha_secret_key,
            'brevo_enabled' => $existing->brevo_enabled,
            'brevo_api_key' => $existing->brevo_api_key,
            'brevo_list_id' => $existing->brevo_list_id,
            'brevo_field_mapping' => $existing->brevo_field_mapping,
            'notify_enabled' => $existing->notify_enabled,
            'notify_recipients' => $existing->notify_recipients,
            'notify_cc' => $existing->notify_cc,
            'notify_bcc' => $existing->notify_bcc,
            'notify_from_name' => $existing->notify_from_name,
            'notify_from_email' => $existing->notify_from_email,
            'notify_subject' => $existing->notify_subject,
            'notify_reply_to_field' => $existing->notify_reply_to_field,
            'notify_body' => $existing->notify_body,
            'autoresponder_enabled' => $existing->autoresponder_enabled,
            'autoresponder_email_field' => $existing->autoresponder_email_field,
            'autoresponder_from_name' => $existing->autoresponder_from_name,
            'autoresponder_from_email' => $existing->autoresponder_from_email,
            'autoresponder_reply_to' => $existing->autoresponder_reply_to,
            'autoresponder_subject' => $existing->autoresponder_subject,
            'autoresponder_body' => $existing->autoresponder_body,
            'spam_alert_enabled' => $existing->spam_alert_enabled === null ? Form::SPAM_ALERT_DEFAULT_ENABLED : (bool) $existing->spam_alert_enabled,
            'spam_alert_threshold' => (int) ($existing->spam_alert_threshold ?: Form::SPAM_ALERT_DEFAULT_THRESHOLD),
            'spam_alert_window_minutes' => (int) ($existing->spam_alert_window_minutes ?: Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES),
            'spam_alert_cooldown_minutes' => (int) ($existing->spam_alert_cooldown_minutes ?: Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES),
            'spam_alert_recipients' => $existing->spam_alert_recipients,
            'file_retention_months' => $existing->file_retention_months,
            'status' => $existing->status,
            'fields' => $existing->fields->map(fn (FormField $f) => [
                'id' => $f->id,
                'key' => $f->key,
                'label' => $f->label,
                'type' => $f->type,
                'required' => (bool) $f->required,
                'placeholder' => $f->placeholder,
                'options' => $f->options,
                'validation' => $f->validation,
                'content' => $f->content,
                'help' => $f->help,
                'sort_order' => $f->sort_order,
            ])->values()->all(),
        ];

        foreach ($patch as $key => $value) {
            if ($key === 'style' && is_array($value) && is_array($base['style'])) {
                // Deep-merge su style.theme così un PATCH di un solo token (es. primary)
                // non cancella gli altri token o customCss già impostati.
                $mergedStyle = $base['style'];
                if (array_key_exists('theme', $value)) {
                    if ($value['theme'] === null) {
                        unset($mergedStyle['theme']);
                    } elseif (is_array($value['theme'])) {
                        $existingTheme = is_array($mergedStyle['theme'] ?? null) ? $mergedStyle['theme'] : [];
                        foreach ($value['theme'] as $tKey => $tVal) {
                            if ($tVal === null || $tVal === '') {
                                unset($existingTheme[$tKey]);
                            } else {
                                $existingTheme[$tKey] = $tVal;
                            }
                        }
                        $mergedStyle['theme'] = $existingTheme;
                    } else {
                        $mergedStyle['theme'] = $value['theme'];
                    }
                }
                if (array_key_exists('customCss', $value)) {
                    $mergedStyle['customCss'] = $value['customCss'];
                }
                // Propaga eventuali chiavi sconosciute così validateStrict() le segnala.
                foreach ($value as $sKey => $sVal) {
                    if ($sKey !== 'theme' && $sKey !== 'customCss') {
                        $mergedStyle[$sKey] = $sVal;
                    }
                }
                $base['style'] = $mergedStyle;
                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * Converte un payload già validato negli attributi salvabili sul model Form.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function extractFormAttributes(array $body, string $defaultStatus = 'draft'): array
    {
        $incomingFields = is_array($body['fields'] ?? null) ? array_values($body['fields']) : [];

        return [
            'project_id' => $this->nullableInt($body['project_id'] ?? null),
            'name' => trim((string) $body['name']),
            'description' => $this->nullableStr($body['description'] ?? null),
            'success_message' => $this->nullableStr($body['success_message'] ?? null),
            'redirect_url' => $this->normalizeUrl($body['redirect_url'] ?? null),
            'allowed_origins' => $this->normalizeOrigins($body['allowed_origins'] ?? null),
            'style' => $this->normalizeStyle($body['style'] ?? null),
            'recaptcha_enabled' => !empty($body['recaptcha_enabled']),
            'recaptcha_site_key' => $this->nullableStr($body['recaptcha_site_key'] ?? null),
            'recaptcha_secret_key' => $this->nullableStr($body['recaptcha_secret_key'] ?? null),
            'brevo_enabled' => !empty($body['brevo_enabled']),
            'brevo_api_key' => $this->nullableStr($body['brevo_api_key'] ?? null),
            'brevo_list_id' => $this->nullableInt($body['brevo_list_id'] ?? null),
            'brevo_field_mapping' => $this->normalizeBrevoMapping($body['brevo_field_mapping'] ?? null, $incomingFields),
            'notify_enabled' => !empty($body['notify_enabled']),
            'notify_recipients' => $this->normalizeEmailList($body['notify_recipients'] ?? null),
            'notify_cc' => $this->normalizeEmailList($body['notify_cc'] ?? null),
            'notify_bcc' => $this->normalizeEmailList($body['notify_bcc'] ?? null),
            'notify_from_name' => $this->normalizeHeaderName($body['notify_from_name'] ?? null),
            'notify_from_email' => $this->normalizeSingleEmail($body['notify_from_email'] ?? null),
            'notify_subject' => $this->nullableStr($body['notify_subject'] ?? null),
            'notify_reply_to_field' => $this->normalizeEmailFieldKey($body['notify_reply_to_field'] ?? null, $incomingFields),
            'notify_body' => $this->nullableStr($body['notify_body'] ?? null),
            'autoresponder_enabled' => !empty($body['autoresponder_enabled']),
            'autoresponder_email_field' => $this->normalizeEmailFieldKey($body['autoresponder_email_field'] ?? null, $incomingFields),
            'autoresponder_from_name' => $this->normalizeHeaderName($body['autoresponder_from_name'] ?? null),
            'autoresponder_from_email' => $this->normalizeSingleEmail($body['autoresponder_from_email'] ?? null),
            'autoresponder_reply_to' => $this->normalizeSingleEmail($body['autoresponder_reply_to'] ?? null),
            'autoresponder_subject' => $this->nullableStr($body['autoresponder_subject'] ?? null),
            'autoresponder_body' => $this->nullableStr($body['autoresponder_body'] ?? null),
            'spam_alert_enabled' => array_key_exists('spam_alert_enabled', $body) ? !empty($body['spam_alert_enabled']) : Form::SPAM_ALERT_DEFAULT_ENABLED,
            'spam_alert_threshold' => is_numeric($body['spam_alert_threshold'] ?? null) ? max(1, min(1000, (int) $body['spam_alert_threshold'])) : Form::SPAM_ALERT_DEFAULT_THRESHOLD,
            'spam_alert_window_minutes' => is_numeric($body['spam_alert_window_minutes'] ?? null) ? max(1, min(1440, (int) $body['spam_alert_window_minutes'])) : Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES,
            'spam_alert_cooldown_minutes' => is_numeric($body['spam_alert_cooldown_minutes'] ?? null) ? max(1, min(1440, (int) $body['spam_alert_cooldown_minutes'])) : Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES,
            'spam_alert_recipients' => $this->normalizeEmailList($body['spam_alert_recipients'] ?? null),
            'file_retention_months' => self::normalizeRetentionMonths($body['file_retention_months'] ?? null),
            'status' => is_string($body['status'] ?? null) ? $body['status'] : $defaultStatus,
        ];
    }

    /**
     * Costruisce un Form e i relativi FormField in memoria (senza toccare il DB),
     * per l'endpoint di preview/dry-run.
     *
     * @param array<string, mixed> $body
     */
    public function buildInMemoryForm(array $body): Form
    {
        $form = new Form([
            'uuid' => 'preview',
            'name' => trim((string) ($body['name'] ?? 'Anteprima')),
            'description' => $this->nullableStr($body['description'] ?? null),
            'style' => $this->normalizeStyle($body['style'] ?? null),
        ]);

        $fields = new Collection();
        foreach (array_values((array) ($body['fields'] ?? [])) as $i => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $type = in_array($raw['type'] ?? '', self::FIELD_TYPES, true) ? (string) $raw['type'] : 'text';
            $fields->push(new FormField(array_merge([
                'key' => $this->slugKey((string) ($raw['key'] ?? ''), $i),
                'label' => trim((string) ($raw['label'] ?? '')),
                'type' => $type,
                'required' => $type === 'privacy_consent' ? true : !empty($raw['required']),
                'placeholder' => $this->nullableStr($raw['placeholder'] ?? null),
                'options' => $this->normalizeOptions($raw['options'] ?? null),
                'validation' => self::normalizeValidationRules($raw['validation'] ?? null),
                'content' => self::normalizeContent($type, $raw['content'] ?? null),
                'help' => self::normalizeHelp($type, $raw['help'] ?? null),
                'sort_order' => isset($raw['sort_order']) ? (int) $raw['sort_order'] : $i,
            ], self::sectionOverrides($type))));
        }
        $form->setRelation('fields', $fields);

        return $form;
    }

    /**
     * Sincronizza i campi su DB in transazione (stessa semantica di FormController::syncFields:
     * cancella prima i campi rimossi per liberare UNIQUE(form_id, key)).
     *
     * @param array<int, array<string, mixed>> $incoming
     */
    public function syncFields(Form $form, array $incoming): void
    {
        DB::connection()->transaction(function () use ($form, $incoming) {
            $existingById = $form->fields()->get()->keyBy('id');
            $existingByKey = $form->fields()->get()->keyBy('key');

            // Su API v1 l'agente può inviare i campi con o senza `id`:
            // se `id` manca ma la `key` esiste già, aggiorniamo quel record.
            $matchedIds = [];
            $resolved = [];
            foreach (array_values($incoming) as $index => $raw) {
                $slug = $this->slugKey((string) ($raw['key'] ?? ''), $index);
                $id = isset($raw['id']) ? (int) $raw['id'] : 0;
                if ($id > 0 && $existingById->has($id)) {
                    $matchedIds[] = $id;
                    $resolved[] = [$id, $index, $raw, $slug];
                } elseif ($existingByKey->has($slug) && !in_array((int) $existingByKey->get($slug)->id, $matchedIds, true)) {
                    $matchedId = (int) $existingByKey->get($slug)->id;
                    $matchedIds[] = $matchedId;
                    $resolved[] = [$matchedId, $index, $raw, $slug];
                } else {
                    $resolved[] = [0, $index, $raw, $slug];
                }
            }

            $toDelete = array_diff($existingById->keys()->all(), $matchedIds);
            if ($toDelete !== []) {
                // Cancellazione record per record così scatta l'hook Auditable di FormField.
                FormField::whereIn('id', $toDelete)->get()->each->delete();
            }

            foreach ($resolved as [$id, $index, $raw, $slug]) {
                $type = (string) ($raw['type'] ?? 'text');
                $data = [
                    'key' => $slug,
                    'label' => trim((string) ($raw['label'] ?? '')),
                    'type' => $type,
                    'required' => $type === 'privacy_consent' ? true : !empty($raw['required']),
                    'placeholder' => $this->nullableStr($raw['placeholder'] ?? null),
                    'options' => $this->normalizeOptions($raw['options'] ?? null),
                    'validation' => self::normalizeValidationRules($raw['validation'] ?? null),
                    'content' => self::normalizeContent($type, $raw['content'] ?? null),
                    'help' => self::normalizeHelp($type, $raw['help'] ?? null),
                    'sort_order' => isset($raw['sort_order']) ? (int) $raw['sort_order'] : $index,
                ];
                $data = self::sectionOverrides($type) + $data;

                if ($id > 0) {
                    $form->fields()->find($id)?->update($data);
                } else {
                    $data['form_id'] = $form->id;
                    FormField::create($data);
                }
            }
        });
    }

    /**
     * Serializza un Form per l'API v1:
     * - maschera sempre i segreti (`recaptcha_secret_key`, `brevo_api_key`),
     * - espone `embed_url`, `embed_snippet` e `admin_url` pronti all'uso per l'agente.
     *
     * @return array<string, mixed>
     */
    public function serializeForApi(Form $form, string $appUrl, bool $includeFields = true): array
    {
        $base = rtrim($appUrl, '/');
        $embedUrl = $base . '/embed.js';
        $embedSnippet = '<div data-ecf-form="' . $form->uuid . '"></div>' . "\n"
            . '<script src="' . $embedUrl . '" async></script>';
        $adminUrl = $base . '/#/forms/' . $form->id;

        $projectId = $form->project_id !== null ? (int) $form->project_id : null;
        $projectSummary = null;
        if ($projectId !== null) {
            try {
                $proj = $form->relationLoaded('project') ? $form->getRelation('project') : Project::find($projectId);
                if ($proj instanceof Project) {
                    $projectSummary = ['id' => (int) $proj->id, 'name' => $proj->name];
                }
            } catch (\Illuminate\Database\QueryException) {
                // Schema di test isolato privo di tabella `projects`.
            }
        }

        $data = [
            'id' => $form->id,
            'project_id' => $projectId,
            'project' => $projectSummary,
            'uuid' => $form->uuid,
            'name' => $form->name,
            'description' => $form->description,
            'status' => $form->status,
            'success_message' => $form->success_message,
            'redirect_url' => $form->redirect_url,
            'allowed_origins' => $form->allowed_origins,
            'style' => $form->style,
            'recaptcha_enabled' => (bool) $form->recaptcha_enabled,
            'recaptcha_site_key' => $form->recaptcha_site_key,
            'has_recaptcha_secret' => is_string($form->recaptcha_secret_key) && $form->recaptcha_secret_key !== '',
            'brevo_enabled' => (bool) $form->brevo_enabled,
            'has_brevo_api_key' => is_string($form->brevo_api_key) && $form->brevo_api_key !== '',
            'brevo_list_id' => $form->brevo_list_id,
            'brevo_field_mapping' => $form->brevo_field_mapping,
            'notify_enabled' => (bool) $form->notify_enabled,
            'notify_recipients' => $form->notify_recipients,
            'notify_cc' => $form->notify_cc,
            'notify_bcc' => $form->notify_bcc,
            'notify_from_name' => $form->notify_from_name,
            'notify_from_email' => $form->notify_from_email,
            'notify_subject' => $form->notify_subject,
            'notify_reply_to_field' => $form->notify_reply_to_field,
            'notify_body' => $form->notify_body,
            'autoresponder_enabled' => (bool) $form->autoresponder_enabled,
            'autoresponder_email_field' => $form->autoresponder_email_field,
            'autoresponder_from_name' => $form->autoresponder_from_name,
            'autoresponder_from_email' => $form->autoresponder_from_email,
            'autoresponder_reply_to' => $form->autoresponder_reply_to,
            'autoresponder_subject' => $form->autoresponder_subject,
            'autoresponder_body' => $form->autoresponder_body,
            'spam_alert_enabled' => $form->spam_alert_enabled === null ? Form::SPAM_ALERT_DEFAULT_ENABLED : (bool) $form->spam_alert_enabled,
            'spam_alert_threshold' => (int) ($form->spam_alert_threshold ?: Form::SPAM_ALERT_DEFAULT_THRESHOLD),
            'spam_alert_window_minutes' => (int) ($form->spam_alert_window_minutes ?: Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES),
            'spam_alert_cooldown_minutes' => (int) ($form->spam_alert_cooldown_minutes ?: Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES),
            'spam_alert_recipients' => $form->spam_alert_recipients,
            'file_retention_months' => $form->file_retention_months,
            'embed_url' => $embedUrl,
            'embed_snippet' => $embedSnippet,
            'admin_url' => $adminUrl,
            'warnings' => $form->operationalWarnings(),
            'created_at' => optional($form->created_at)->toIso8601String(),
            'updated_at' => optional($form->updated_at)->toIso8601String(),
        ];

        if ($includeFields) {
            $data['fields'] = $form->fields->map(fn (FormField $f) => [
                'id' => $f->id,
                'key' => $f->key,
                'label' => $f->label,
                'type' => $f->type,
                'required' => (bool) $f->required,
                'placeholder' => $f->placeholder,
                'options' => $f->options,
                'validation' => $f->validation,
                'content' => $f->content,
                'help' => $f->help,
                'sort_order' => $f->sort_order,
            ])->values()->all();
        }

        return $data;
    }

    public function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    // --- Validatori strict interni ---------------------------------------

    /**
     * @param mixed $style
     * @param array<string, string[]> $errors
     */
    private function validateStyleStrict(mixed $style, array &$errors): void
    {
        if (!is_array($style)) {
            $errors['style'][] = 'style deve essere un oggetto con chiavi opzionali "theme" e "customCss".';
            return;
        }

        foreach (array_keys($style) as $k) {
            if (!in_array((string) $k, ['theme', 'customCss'], true)) {
                $errors["style.{$k}"][] = "Chiave style sconosciuta '{$k}'. Chiavi ammesse: theme, customCss.";
            }
        }

        if (array_key_exists('theme', $style) && $style['theme'] !== null) {
            if (!is_array($style['theme'])) {
                $errors['style.theme'][] = 'style.theme deve essere un oggetto token => valore.';
            } else {
                $allowedTokens = [...array_keys(Form::THEME_DEFAULTS), ...self::THEME_EXTRA_TOKENS];
                foreach ($style['theme'] as $token => $val) {
                    $token = (string) $token;
                    if (!in_array($token, $allowedTokens, true)) {
                        $errors["style.theme.{$token}"][] = "Token tema sconosciuto '{$token}'. Token ammessi: " . implode(', ', $allowedTokens) . '.';
                        continue;
                    }
                    if ($val === null || $val === '') {
                        continue;
                    }
                    if (!is_string($val)) {
                        $errors["style.theme.{$token}"][] = "Il token '{$token}' deve essere una stringa.";
                        continue;
                    }
                    $clean = trim($val);
                    if (preg_match('/[;{}<>]/', $clean)) {
                        $errors["style.theme.{$token}"][] = "Il token '{$token}' contiene caratteri CSS non ammessi (; { } < >).";
                        continue;
                    }
                    if ($token === 'maxWidth' && !preg_match('/^(\d{1,4}(px|%)|none)$/', $clean)) {
                        $errors['style.theme.maxWidth'][] = "Valore maxWidth non valido '{$clean}'. Usa es. '720px', '100%' o 'none'.";
                    }
                    if ($token === 'align' && !in_array($clean, ['left', 'center', 'right'], true)) {
                        $errors['style.theme.align'][] = "Valore align non valido '{$clean}'. Valori ammessi: left, center, right.";
                    }
                    if ($token === 'googleFont' && !GoogleFonts::isValid($clean)) {
                        $errors['style.theme.googleFont'][] = "Font Google non supportato '{$clean}'. Esempi validi: "
                            . implode(', ', array_slice(GoogleFonts::POPULAR, 0, 8))
                            . ' (elenco completo in GET /api/v1/schema).';
                    }
                }
            }
        }

        if (array_key_exists('customCss', $style) && $style['customCss'] !== null) {
            if (!is_string($style['customCss'])) {
                $errors['style.customCss'][] = 'style.customCss deve essere una stringa.';
            } elseif (mb_strlen($style['customCss']) > 20000) {
                $errors['style.customCss'][] = 'style.customCss non può superare i 20.000 caratteri.';
            }
        }
    }

    /**
     * @param array<int, mixed> $fields
     * @param array<string, string[]> $errors
     */
    private function validateFieldsStrict(array $fields, array &$errors): void
    {
        $seenKeys = [];
        $allowedFieldProps = ['id', 'key', 'label', 'type', 'required', 'placeholder', 'options', 'validation', 'content', 'help', 'sort_order'];

        foreach ($fields as $i => $f) {
            if (!is_array($f)) {
                $errors["fields.{$i}"][] = 'Ogni elemento di fields deve essere un oggetto.';
                continue;
            }

            foreach (array_keys($f) as $prop) {
                if (!in_array((string) $prop, $allowedFieldProps, true)) {
                    $errors["fields.{$i}.{$prop}"][] = "Proprietà campo sconosciuta '{$prop}'. Ammesse: " . implode(', ', $allowedFieldProps) . '.';
                }
            }

            $label = trim((string) ($f['label'] ?? ''));
            $isSection = ($f['type'] ?? '') === 'section';
            if ($label === '' && !$isSection) {
                $errors["fields.{$i}.label"][] = 'La label è obbligatoria.';
            } elseif (mb_strlen($label) > 190) {
                $errors["fields.{$i}.label"][] = 'La label non può superare i 190 caratteri.';
            }

            $type = $f['type'] ?? '';
            if (!is_string($type) || !in_array($type, self::FIELD_TYPES, true)) {
                $errors["fields.{$i}.type"][] = "Tipo campo non valido '" . (is_scalar($type) ? (string) $type : gettype($type)) . "'. Valori ammessi: " . implode(', ', self::FIELD_TYPES) . '.';
            }

            $key = $this->slugKey((string) ($f['key'] ?? ''), $i);
            if (in_array($key, $seenKeys, true)) {
                $errors["fields.{$i}.key"][] = "Chiave duplicata: {$key}.";
            }
            $seenKeys[] = $key;

            // content: solo per le sezioni (testo in mini-markdown).
            if (array_key_exists('content', $f) && $f['content'] !== null) {
                if (!$isSection) {
                    $errors["fields.{$i}.content"][] = 'content è ammesso solo sui campi di tipo section.';
                } elseif (!is_string($f['content'])) {
                    $errors["fields.{$i}.content"][] = 'content deve essere una stringa (mini-markdown) oppure null.';
                } elseif (mb_strlen($f['content']) > FormField::CONTENT_MAX_LENGTH) {
                    $errors["fields.{$i}.content"][] = 'content non può superare i ' . FormField::CONTENT_MAX_LENGTH . ' caratteri.';
                }
            }
            if ($type === 'hidden' && !empty($f['required'])) {
                $errors["fields.{$i}.required"][] = 'Un campo hidden non può essere obbligatorio: il visitatore non lo vede e non potrebbe correggerlo.';
            }

            // help: testo semplice sotto il controllo, non per sezioni né campi nascosti.
            if (array_key_exists('help', $f) && $f['help'] !== null) {
                if (in_array($type, ['section', 'hidden'], true)) {
                    $errors["fields.{$i}.help"][] = 'help non è ammesso sui campi di tipo section o hidden.';
                } elseif (!is_string($f['help'])) {
                    $errors["fields.{$i}.help"][] = 'help deve essere una stringa (testo semplice) oppure null.';
                } elseif (mb_strlen($f['help']) > FormField::HELP_MAX_LENGTH) {
                    $errors["fields.{$i}.help"][] = 'help non può superare i ' . FormField::HELP_MAX_LENGTH . ' caratteri.';
                }
            }
            if ($isSection && $label === '' && trim((string) ($f['content'] ?? '')) === '') {
                $errors["fields.{$i}.label"][] = 'Una sezione richiede almeno un titolo (label) o un testo (content).';
            }

            // Opzioni obbligatorie per select / radio / checkbox.
            if (is_string($type) && in_array($type, self::OPTION_FIELD_TYPES, true)) {
                $normalizedOpts = $this->normalizeOptions($f['options'] ?? null);
                if ($normalizedOpts === null) {
                    $errors["fields.{$i}.options"][] = "Il tipo '{$type}' richiede almeno un'opzione in options (es. [{\"value\":\"a\",\"label\":\"Opzione A\"}] o [\"Opzione A\"]).";
                }
            }

            // Validazioni del singolo campo.
            $val = $f['validation'] ?? null;
            if ($val !== null && !is_array($val)) {
                $errors["fields.{$i}.validation"][] = 'validation deve essere un oggetto oppure null.';
                $val = [];
            }
            $val = is_array($val) ? $val : [];

            foreach (array_keys($val) as $vKey) {
                if (!in_array((string) $vKey, self::VALIDATION_KEYS, true)) {
                    $errors["fields.{$i}.validation.{$vKey}"][] = "Regola validation sconosciuta '{$vKey}'. Ammesse: " . implode(', ', self::VALIDATION_KEYS) . '.';
                }
            }

            if (isset($val['icon']) && $val['icon'] !== '' && $val['icon'] !== null) {
                $icon = (string) $val['icon'];
                if (!FieldIcons::isValid($icon)) {
                    $errors["fields.{$i}.validation.icon"][] = "Icona non valida '{$icon}'. Valori ammessi: " . implode(', ', FieldIcons::names()) . '.';
                }
            }

            if ($type === 'privacy_consent') {
                if (self::normalizePrivacyLinkUrl($val['link_url'] ?? null) === null) {
                    $errors["fields.{$i}.validation.link_url"][] = 'Il campo privacy_consent richiede validation.link_url con una URL http(s) valida o un percorso relativo (es. /privacy.html).';
                }
            }

            if (array_key_exists('auto', $val) && $val['auto'] !== null && $val['auto'] !== '') {
                if ($type !== 'hidden') {
                    $errors["fields.{$i}.validation.auto"][] = 'auto è ammesso solo sui campi di tipo hidden.';
                } elseif (!is_string($val['auto']) || !in_array($val['auto'], FormField::AUTO_SOURCES, true)) {
                    $errors["fields.{$i}.validation.auto"][] = 'Sorgente auto non valida. Ammesse: ' . implode(', ', FormField::AUTO_SOURCES) . '.';
                }
            }

            if ($type === 'file') {
                if (array_key_exists('max_files', $val) && $val['max_files'] !== null) {
                    $mf = $val['max_files'];
                    if (!is_int($mf) || $mf < 1 || $mf > FileTypes::MAX_FILES_PER_FIELD) {
                        $errors["fields.{$i}.validation.max_files"][] = 'max_files deve essere un intero tra 1 e ' . FileTypes::MAX_FILES_PER_FIELD . '.';
                    }
                }
                if (array_key_exists('accept', $val) && $val['accept'] !== null) {
                    if (!is_array($val['accept']) || $val['accept'] === []) {
                        $errors["fields.{$i}.validation.accept"][] = 'accept deve essere un array non vuoto di formati. Ammessi: ' . implode(', ', FileTypes::tokens()) . '.';
                    } else {
                        foreach ($val['accept'] as $tok) {
                            if (!is_string($tok) || !FileTypes::isValidToken(strtolower($tok))) {
                                $errors["fields.{$i}.validation.accept"][] = "Formato non ammesso '" . (is_scalar($tok) ? (string) $tok : gettype($tok)) . "'. Ammessi: " . implode(', ', FileTypes::tokens()) . '.';
                            }
                        }
                    }
                }
            } elseif (array_key_exists('max_files', $val) || array_key_exists('accept', $val)) {
                $errors["fields.{$i}.validation"][] = 'max_files e accept sono ammessi solo sui campi di tipo file.';
            }

            if ($type === 'time_slot') {
                foreach (['start_time', 'end_time'] as $tk) {
                    if (isset($val[$tk]) && $val[$tk] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $val[$tk])) {
                        $errors["fields.{$i}.validation.{$tk}"][] = "Formato ora non valido per {$tk} (atteso HH:MM, es. 09:00).";
                    }
                }
                if (isset($val['step']) && $val['step'] !== '' && (!is_numeric($val['step']) || (int) $val['step'] < 5 || (int) $val['step'] > 720)) {
                    $errors["fields.{$i}.validation.step"][] = 'step deve essere un intero tra 5 e 720 minuti.';
                }
            }
        }

        $this->validateLinkedDatesStrict($fields, $errors);
    }

    /**
     * Date collegate: validation.min_field / max_field ammessi solo sui campi date
     * e devono puntare alla key di un ALTRO campo date dello stesso form.
     *
     * @param array<int|string, mixed> $fields
     * @param array<string, string[]> $errors
     */
    private function validateLinkedDatesStrict(array $fields, array &$errors): void
    {
        $dateKeys = [];
        foreach ($fields as $i => $f) {
            if (is_array($f) && ($f['type'] ?? '') === 'date') {
                $dateKeys[] = $this->slugKey((string) ($f['key'] ?? ''), (int) $i);
            }
        }

        foreach ($fields as $i => $f) {
            if (!is_array($f) || !is_array($f['validation'] ?? null)) {
                continue;
            }
            $ownKey = $this->slugKey((string) ($f['key'] ?? ''), (int) $i);
            foreach (['min_field', 'max_field'] as $rule) {
                $ref = $f['validation'][$rule] ?? null;
                if ($ref === null || $ref === '') {
                    continue;
                }
                if (($f['type'] ?? '') !== 'date') {
                    $errors["fields.{$i}.validation.{$rule}"][] = "{$rule} è ammesso solo sui campi di tipo date.";
                } elseif (!is_string($ref) || $ref === $ownKey || !in_array($ref, $dateKeys, true)) {
                    $errors["fields.{$i}.validation.{$rule}"][] = "{$rule} deve essere la key di un altro campo date del form.";
                }
            }
        }
    }

    // --- Normalizzatori --------------------------------------------------

    /** @return string[]|null */
    private function normalizeOrigins(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $clean = array_values(array_filter(array_map(
            fn ($o) => trim((string) $o),
            $value
        ), fn ($o) => $o !== ''));

        return $clean === [] ? null : $clean;
    }

    /** @return string[]|null */
    private function normalizeEmailList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $out = [];
        $seen = [];
        foreach ($value as $item) {
            $email = trim((string) $item);
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($email);
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $out[] = $email;
        }

        return $out === [] ? null : $out;
    }

    /** @param array<int, mixed> $incomingFields */
    private function normalizeEmailFieldKey(mixed $value, array $incomingFields): ?string
    {
        $raw = is_string($value) ? trim($value) : '';
        if ($raw === '') {
            return null;
        }

        $target = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($raw)), '_');
        if ($target === '') {
            return null;
        }

        foreach ($incomingFields as $i => $f) {
            if (is_array($f) && ($f['type'] ?? '') === 'email' && $this->slugKey((string) ($f['key'] ?? ''), (int) $i) === $target) {
                return $target;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function normalizeStyle(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $allowedTokens = [...array_keys(Form::THEME_DEFAULTS), ...self::THEME_EXTRA_TOKENS];
        $theme = [];
        $rawTheme = is_array($value['theme'] ?? null) ? $value['theme'] : [];
        foreach ($allowedTokens as $token) {
            $v = $rawTheme[$token] ?? null;
            if (is_string($v) && trim($v) !== '') {
                $clean = trim(str_replace([';', '{', '}', '<', '>'], '', $v));
                if ($token === 'maxWidth' && !preg_match('/^(\d{1,4}(px|%)|none)$/', $clean)) {
                    continue;
                }
                if ($token === 'align' && !in_array($clean, ['left', 'center', 'right'], true)) {
                    continue;
                }
                if ($token === 'googleFont' && !GoogleFonts::isValid($clean)) {
                    continue;
                }
                $theme[$token] = $clean;
            }
        }

        $customCss = is_string($value['customCss'] ?? null) ? trim($value['customCss']) : '';
        $customCss = mb_substr($customCss, 0, 20000);

        $out = [];
        if ($theme !== []) {
            $out['theme'] = $theme;
        }
        if ($customCss !== '') {
            $out['customCss'] = $customCss;
        }

        return $out === [] ? null : $out;
    }

    /**
     * @param array<int, mixed> $incomingFields
     * @return array<string, string>|null
     */
    private function normalizeBrevoMapping(mixed $value, array $incomingFields): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $validKeys = [];
        foreach ($incomingFields as $i => $f) {
            // File e sezioni non hanno un valore sensato da sincronizzare su Brevo.
            if (is_array($f) && !in_array($f['type'] ?? '', ['file', 'section'], true)) {
                $validKeys[] = $this->slugKey((string) ($f['key'] ?? ''), (int) $i);
            }
        }

        $out = [];
        foreach ($value as $attr => $fieldKey) {
            $attr = trim((string) $attr);
            $fieldKey = trim((string) $fieldKey);
            if ($attr !== '' && $fieldKey !== '' && in_array($fieldKey, $validKeys, true)) {
                $out[$attr] = $fieldKey;
            }
        }

        return $out === [] ? null : $out;
    }

    /** @return array<int, array{value: string, label: string}>|null */
    private function normalizeOptions(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        $out = [];
        foreach ($value as $opt) {
            if (is_array($opt)) {
                $v = trim((string) ($opt['value'] ?? $opt['label'] ?? ''));
                $l = trim((string) ($opt['label'] ?? $opt['value'] ?? ''));
            } else {
                $v = $l = trim((string) $opt);
            }
            if ($v !== '' || $l !== '') {
                $out[] = ['value' => $v, 'label' => $l];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Whitelist e normalizzazione di `validation`: unica implementazione,
     * usata sia dall'API v1 sia dall'editor admin (FormController).
     *
     * @return array<string, mixed>|null
     */
    public static function normalizeValidationRules(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $boolKeys = ['exclude_past', 'exclude_weekends'];
        $out = [];
        foreach (self::VALIDATION_KEYS as $k) {
            if (in_array($k, $boolKeys, true)) {
                if (!empty($value[$k])) {
                    $out[$k] = true;
                }
                continue;
            }
            if (isset($value[$k]) && $value[$k] !== '' && $value[$k] !== null) {
                if ($k === 'link_url') {
                    $url = self::normalizePrivacyLinkUrl($value[$k]);
                    if ($url !== null) {
                        $out[$k] = $url;
                    }
                    continue;
                }
                if ($k === 'icon') {
                    $icon = (string) $value[$k];
                    if (FieldIcons::isValid($icon)) {
                        $out[$k] = $icon;
                    }
                    continue;
                }
                if ($k === 'max_files') {
                    if (is_numeric($value[$k])) {
                        $out[$k] = max(1, min(FileTypes::MAX_FILES_PER_FIELD, (int) $value[$k]));
                    }
                    continue;
                }
                if ($k === 'accept') {
                    if (is_array($value[$k])) {
                        $tokens = array_values(array_unique(array_filter(
                            array_map(static fn ($t) => strtolower(trim((string) $t)), $value[$k]),
                            static fn (string $t) => FileTypes::isValidToken($t)
                        )));
                        if ($tokens !== []) {
                            $out[$k] = $tokens;
                        }
                    }
                    continue;
                }
                if ($k === 'auto') {
                    if (is_string($value[$k]) && in_array($value[$k], FormField::AUTO_SOURCES, true)) {
                        $out[$k] = $value[$k];
                    }
                    continue;
                }
                if ($k === 'min_field' || $k === 'max_field') {
                    // Riferimento a un altro campo data: solo la sua key (slug).
                    if (is_string($value[$k]) && preg_match('/^[a-z0-9_]{1,100}$/', $value[$k]) === 1) {
                        $out[$k] = $value[$k];
                    }
                    continue;
                }
                $out[$k] = in_array($k, ['regex', 'link_text', 'start_time', 'end_time', 'placeholder_label'], true)
                    ? (string) $value[$k]
                    : $value[$k];
            }
        }

        return $out === [] ? null : $out;
    }

    private function slugKey(string $key, int $index): string
    {
        $key = strtolower(trim($key));
        $key = preg_replace('/[^a-z0-9_]+/', '_', $key) ?? '';
        $key = trim($key, '_');

        return $key !== '' ? $key : 'field_' . ($index + 1);
    }

    private function nullableStr(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    private function normalizeSingleEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $email = strtolower(trim((string) preg_replace('/[\r\n]+/', '', $value)));

        return ($email !== '' && mb_strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ? $email
            : null;
    }

    private function normalizeHeaderName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\r\n]+/', ' ', $value));

        return $clean !== '' ? mb_substr($clean, 0, 190) : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function normalizeUrl(mixed $value): ?string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    /**
     * Valida e normalizza `validation.link_url` per i campi `privacy_consent`.
     *
     * Accetta:
     * - URL assoluti validi `http://` o `https://`;
     * - percorsi root-relative con singolo `/` iniziale (es. `/privacy.html`, `/it/privacy?lang=it#top`);
     * - percorsi relativi semplici senza schema (es. `privacy.html`, `legal/privacy.html`).
     *
     * Rifiuta rigorosamente URL protocol-relative (`//evil.com`), schemi non-HTTP
     * (`javascript:`, `data:`, `vbscript:`, `file:`, `ftp:`, anche case misto),
     * stringhe vuote, whitespace, caratteri di controllo, `<`, `>`, `"`, `'` e `\`.
     */
    public static function normalizePrivacyLinkUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        // Blocca caratteri di controllo (incl. CR, LF, TAB, NUL) prima di qualsiasi trim.
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        $url = trim($value, ' ');
        if ($url === '' || mb_strlen($url) > 2048) {
            return null;
        }

        // Blocca whitespace interno, angle bracket, apici e backslash (XSS / open redirect).
        if (preg_match('/[\s<>"\'\\\\]/u', $url) === 1) {
            return null;
        }

        // 1) URL assoluti http:// o https://
        if (preg_match('#^https?://#i', $url) === 1) {
            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                return null;
            }
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $host = (string) parse_url($url, PHP_URL_HOST);

            return in_array($scheme, ['http', 'https'], true) && $host !== '' ? $url : null;
        }

        // 2) Blocca URL protocol-relative (//evil.com/...)
        if (str_starts_with($url, '//')) {
            return null;
        }

        // 3) Percorsi root-relative con singolo `/` iniziale (es. /privacy.html, /it/privacy?lang=it#top)
        if (str_starts_with($url, '/')) {
            $parsed = parse_url($url);
            if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
                return null;
            }

            return $url;
        }

        // 4) Percorsi relativi semplici senza schema (es. privacy.html, legal/privacy.html)
        // Qualunque `:` prima di `/`, `?` o `#` viene rifiutato (blocca javascript:, data:, vbscript:, ftp:, file:, ...).
        $firstPart = preg_split('#[/?\#]#', $url, 2)[0] ?? '';
        if ($firstPart === '' || str_contains($firstPart, ':')) {
            return null;
        }

        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
            return null;
        }

        if (preg_match('#^[a-zA-Z0-9._~%-]+(?:/[a-zA-Z0-9._~%-]*)*(?:\?[a-zA-Z0-9._~%!$&()*+,;=:@/?-]*)?(?:\#[a-zA-Z0-9._~%!$&()*+,;=:@/?-]*)?$#', $url) !== 1) {
            return null;
        }

        return $url;
    }
}
