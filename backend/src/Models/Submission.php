<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $form_id
 * @property array $payload
 * @property string|null $source_url
 * @property string|null $ip
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon|null $brevo_synced_at
 * @property string|null $brevo_sync_error
 * @property \Illuminate\Support\Carbon|null $notify_sent_at
 * @property string|null $notify_error
 * @property \Illuminate\Support\Carbon|null $autoresponder_sent_at
 * @property string|null $autoresponder_error
 * @property bool $is_imported
 */
class Submission extends Model
{
    protected $table = 'submissions';

    // Solo created_at (vedi migrazione): niente updated_at.
    public const UPDATED_AT = null;

    protected $fillable = [
        'form_id',
        'payload',
        'source_url',
        'ip',
        'user_agent',
        'is_imported',
    ];

    protected $casts = [
        'payload' => 'array',
        'brevo_synced_at' => 'datetime',
        'notify_sent_at' => 'datetime',
        'autoresponder_sent_at' => 'datetime',
        'is_imported' => 'boolean',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }
}
