<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;

/**
 * Voce del registro attività interno (audit_logs).
 * Modello strettamente IMMUTABILE: qualsiasi tentativo di aggiornamento o
 * eliminazione via model solleva una LogicException.
 *
 * L'unica cancellazione ammessa è la pulizia pianificata delle voci più
 * vecchie del periodo di conservazione (default: 24 mesi) tramite
 * `AuditLog::pruneOlderThan()`.
 *
 * @property int $id
 * @property string $created_at
 * @property string $request_id
 * @property string $channel
 * @property string $category
 * @property string $action
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string|null $user_email
 * @property string|null $user_role
 * @property int|null $form_id
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $subject_label
 * @property string|null $method
 * @property string|null $url
 * @property int|null $status
 * @property string $outcome
 * @property int|null $duration_ms
 * @property string|null $ip
 * @property string|null $user_agent
 * @property array<string, mixed>|null $properties
 */
class AuditLog extends Model
{
    public const RETENTION_MONTHS = 24;

    protected $table = 'audit_logs';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'created_at',
        'request_id',
        'channel',
        'category',
        'action',
        'user_id',
        'user_name',
        'user_email',
        'user_role',
        'form_id',
        'subject_type',
        'subject_id',
        'subject_label',
        'method',
        'url',
        'status',
        'outcome',
        'duration_ms',
        'ip',
        'user_agent',
        'properties',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'form_id' => 'integer',
        'subject_id' => 'integer',
        'status' => 'integer',
        'duration_ms' => 'integer',
        'properties' => 'array',
    ];

    /**
     * Impedisce qualsiasi modifica di una voce già persistita.
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \LogicException('Le voci del registro attività sono immutabili e non possono essere modificate.');
        }

        return parent::save($options);
    }

    /**
     * Impedisce qualsiasi aggiornamento di massa tramite update() sull'istanza.
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new \LogicException('Le voci del registro attività sono immutabili e non possono essere modificate.');
    }

    /**
     * Impedisce la cancellazione singola di una voce del registro.
     */
    public function delete(): ?bool
    {
        throw new \LogicException('Le voci del registro attività sono immutabili e non possono essere eliminate manualmente.');
    }

    /**
     * Unica procedura autorizzata alla rimozione: elimina le voci più vecchie di
     * $months mesi (default 24). Ritorna il numero di righe eliminate.
     */
    public static function pruneOlderThan(int $months = self::RETENTION_MONTHS, ?\DateTimeInterface $reference = null): int
    {
        $cutoff = self::retentionCutoff($months, $reference);

        return Capsule::table('audit_logs')
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    public static function retentionCutoff(int $months = self::RETENTION_MONTHS, ?\DateTimeInterface $reference = null): string
    {
        $base = $reference !== null
            ? \DateTimeImmutable::createFromInterface($reference)
            : new \DateTimeImmutable('now', new \DateTimeZone('Europe/Rome'));

        return $base->modify("-{$months} months")->format('Y-m-d H:i:s.v');
    }
}
