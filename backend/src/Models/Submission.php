<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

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
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property int|null $deleted_by
 */
class Submission extends Model
{
    use SoftDeletes;

    protected $table = 'submissions';

    // Solo created_at (+ deleted_at gestito da SoftDeletes): niente updated_at.
    public const UPDATED_AT = null;

    protected $fillable = [
        'form_id',
        'payload',
        'source_url',
        'ip',
        'user_agent',
        'is_imported',
        'deleted_by',
    ];

    protected $casts = [
        'payload' => 'array',
        'brevo_synced_at' => 'datetime',
        'notify_sent_at' => 'datetime',
        'autoresponder_sent_at' => 'datetime',
        'is_imported' => 'boolean',
        'deleted_at' => 'datetime',
        'deleted_by' => 'integer',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(SubmissionFile::class)->orderBy('id');
    }

    public function deletedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
