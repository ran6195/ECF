<?php

declare(strict_types=1);

namespace Ecf\Models;

use Ecf\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $form_id
 * @property string $key
 * @property string $label
 * @property string $type
 * @property bool $required
 * @property string|null $placeholder
 * @property array|null $options
 * @property array|null $validation
 * @property string|null $content testo del blocco "section" (mini-markdown)
 * @property string|null $help testo di aiuto sotto il controllo (testo semplice)
 * @property int $sort_order
 */
class FormField extends Model
{
    use Auditable;

    protected $table = 'form_fields';

    protected $fillable = [
        'form_id',
        'key',
        'label',
        'type',
        'required',
        'placeholder',
        'options',
        'validation',
        'content',
        'help',
        'sort_order',
    ];

    protected $casts = [
        'required' => 'boolean',
        'options' => 'array',
        'validation' => 'array',
        'sort_order' => 'integer',
    ];

    /**
     * Tipi che non raccolgono dati (solo presentazione): esclusi da
     * validazione, payload, riepilogo email, colonne submission, CSV, Brevo.
     */
    public const NON_INPUT_TYPES = ['section'];

    /** Lunghezza massima del testo di un blocco section. */
    public const CONTENT_MAX_LENGTH = 5000;

    /** Lunghezza massima del testo di aiuto (colonna VARCHAR(500)). */
    public const HELP_MAX_LENGTH = 500;

    /**
     * Sorgenti di compilazione automatica dei campi hidden (validation.auto),
     * lette da embed.js nella pagina ospite: referrer = document.referrer,
     * page_url/page_title = pagina corrente, utm_* / gclid / fbclid = query string corrente.
     */
    public const AUTO_SOURCES = [
        'page_url', 'page_title', 'referrer',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'gclid', 'fbclid',
    ];

    /** Lunghezza massima salvata per un valore compilato automaticamente. */
    public const AUTO_MAX_LENGTH = 1000;

    public function isInput(): bool
    {
        return !in_array($this->type, self::NON_INPUT_TYPES, true);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    public function auditType(): string
    {
        return 'form_field';
    }

    public function auditLabel(): ?string
    {
        $title = $this->label ?: $this->key;

        return $title ? "{$title} ({$this->type})" : null;
    }

    public function auditFormId(): ?int
    {
        return $this->form_id !== null ? (int) $this->form_id : null;
    }
}
