<?php

declare(strict_types=1);

namespace Ecf\Models;

use Ecf\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $project_id
 * @property string $uuid
 * @property string $name
 * @property string|null $description
 * @property string|null $success_message
 * @property string|null $redirect_url
 * @property array|null $allowed_origins
 * @property bool $recaptcha_enabled
 * @property string|null $recaptcha_site_key
 * @property string|null $recaptcha_secret_key
 * @property bool $brevo_enabled
 * @property string|null $brevo_api_key
 * @property int|null $brevo_list_id
 * @property array|null $brevo_field_mapping
 * @property bool $notify_enabled
 * @property array|null $notify_recipients
 * @property array|null $notify_cc
 * @property array|null $notify_bcc
 * @property string|null $notify_from_name
 * @property string|null $notify_from_email
 * @property string|null $notify_subject
 * @property string|null $notify_reply_to_field
 * @property string|null $notify_body
 * @property bool $autoresponder_enabled
 * @property string|null $autoresponder_email_field
 * @property string|null $autoresponder_from_name
 * @property string|null $autoresponder_from_email
 * @property string|null $autoresponder_reply_to
 * @property string|null $autoresponder_subject
 * @property string|null $autoresponder_body
 * @property bool $spam_alert_enabled
 * @property int $spam_alert_threshold
 * @property int $spam_alert_window_minutes
 * @property int $spam_alert_cooldown_minutes
 * @property array|null $spam_alert_recipients
 * @property int|null $file_retention_months
 * @property string $status
 */
class Form extends Model
{
    use Auditable;

    protected $table = 'forms';

    protected $fillable = [
        'project_id',
        'uuid',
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
    ];

    protected $casts = [
        'project_id' => 'integer',
        'allowed_origins' => 'array',
        'style' => 'array',
        'recaptcha_enabled' => 'boolean',
        'brevo_enabled' => 'boolean',
        'brevo_field_mapping' => 'array',
        'notify_enabled' => 'boolean',
        'notify_recipients' => 'array',
        'notify_cc' => 'array',
        'notify_bcc' => 'array',
        'autoresponder_enabled' => 'boolean',
        'spam_alert_enabled' => 'boolean',
        'spam_alert_threshold' => 'integer',
        'spam_alert_window_minutes' => 'integer',
        'spam_alert_cooldown_minutes' => 'integer',
        'spam_alert_recipients' => 'array',
        'file_retention_months' => 'integer',
    ];

    /** Valori di default per la configurazione avvisi anti-spam per-form. */
    public const SPAM_ALERT_DEFAULT_ENABLED = true;
    public const SPAM_ALERT_DEFAULT_THRESHOLD = 5;
    public const SPAM_ALERT_DEFAULT_WINDOW_MINUTES = 60;
    public const SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES = 60;

    /**
     * Valori di default del tema (usati quando il form non li sovrascrive).
     * @var array<string, string>
     */
    public const THEME_DEFAULTS = [
        'primary' => '#4f46e5',
        'primaryHover' => '#4338ca',
        'text' => '#1f2937',
        'background' => '#ffffff',
        'border' => '#e5e7eb',
        'radius' => '8px',
        'fontFamily' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'buttonText' => '#ffffff',
        'maxWidth' => '720px',
        'align' => 'center',
        'submitLabel' => 'Invia',
    ];

    /**
     * Tema risolto: default + override del form.
     *
     * `submitBg` non ha un default fisso in THEME_DEFAULTS: se il form non lo
     * imposta esplicitamente, il bottone segue `primary` (comportamento identico
     * a prima dell'introduzione del colore custom del bottone). Un default fisso
     * "congelerebbe" silenziosamente il colore del bottone al primo salvataggio
     * di qualunque form esistente, sganciandolo dal `primary` reale in uso.
     *
     * @return array<string, string>
     */
    public function theme(): array
    {
        $style = $this->style ?? [];
        $theme = is_array($style['theme'] ?? null) ? $style['theme'] : [];

        $resolved = array_merge(self::THEME_DEFAULTS, array_filter(
            $theme,
            fn ($v) => is_string($v) && $v !== ''
        ));

        $resolved['submitBg'] = (is_string($theme['submitBg'] ?? null) && $theme['submitBg'] !== '')
            ? $theme['submitBg']
            : $resolved['primary'];

        return $resolved;
    }

    public function customCss(): string
    {
        $style = $this->style ?? [];

        return is_string($style['customCss'] ?? null) ? $style['customCss'] : '';
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(FormField::class)->orderBy('sort_order')->orderBy('id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    public function brevoAttributes(): HasMany
    {
        return $this->hasMany(BrevoAttribute::class)->orderBy('name');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * True se il form accetta richieste da qualunque origine (whitelist vuota).
     */
    public function isOpenOrigin(): bool
    {
        return empty($this->allowed_origins);
    }

    /**
     * True se reCAPTCHA è attivo e configurato correttamente (chiavi presenti).
     */
    public function recaptchaActive(): bool
    {
        return (bool) $this->recaptcha_enabled
            && is_string($this->recaptcha_site_key) && $this->recaptcha_site_key !== ''
            && is_string($this->recaptcha_secret_key) && $this->recaptcha_secret_key !== '';
    }

    /**
     * True se la sincronizzazione Brevo è attiva e configurata correttamente
     * (chiave, lista e mappatura dell'email tutte presenti).
     */
    public function brevoActive(): bool
    {
        $mapping = $this->brevo_field_mapping ?? [];

        return (bool) $this->brevo_enabled
            && is_string($this->brevo_api_key) && $this->brevo_api_key !== ''
            && $this->brevo_list_id !== null
            && is_array($mapping) && !empty($mapping['EMAIL']);
    }

    /**
     * True se le notifiche email ai destinatari sono attive e c'è almeno un indirizzo.
     */
    public function notifyActive(): bool
    {
        return (bool) $this->notify_enabled
            && is_array($this->notify_recipients)
            && $this->notify_recipients !== [];
    }

    /**
     * True se l'autoresponder è attivo e configurato (campo email + testo).
     */
    public function autoresponderActive(): bool
    {
        return (bool) $this->autoresponder_enabled
            && is_string($this->autoresponder_email_field) && $this->autoresponder_email_field !== ''
            && is_string($this->autoresponder_body) && trim($this->autoresponder_body) !== '';
    }

    /**
     * Avvisi operativi non bloccanti sullo stato del form (usati in admin, API v1 e MCP).
     *
     * @return string[]
     */
    public function operationalWarnings(): array
    {
        if (!$this->isActive()) {
            return [];
        }

        $warnings = [];
        if (!$this->notifyActive() && !$this->brevoActive()) {
            $warnings[] = $this->notify_enabled
                ? 'Il form è attivo con le notifiche abilitate ma senza destinatari email configurati.'
                : 'Il form è attivo ma non ha né notifiche email né sincronizzazione Brevo attive: le nuove submission saranno visibili solo nel pannello ECF.';
        }

        return $warnings;
    }

    public function auditType(): string
    {
        return 'form';
    }

    public function auditLabel(): ?string
    {
        return $this->name ?: $this->uuid;
    }

    public function auditFormId(): ?int
    {
        return $this->id !== null ? (int) $this->id : null;
    }
}
