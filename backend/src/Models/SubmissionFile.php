<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Metadati di un file caricato da un campo di tipo "file".
 * Il binario vive su disco (FileStorage), mai nella webroot.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $form_id
 * @property string $field_key
 * @property string $original_name
 * @property string $stored_path percorso relativo alla radice di storage
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SubmissionFile extends Model
{
    protected $table = 'submission_files';

    public const UPDATED_AT = null;

    protected $fillable = [
        'submission_id',
        'form_id',
        'field_key',
        'original_name',
        'stored_path',
        'mime',
        'size',
        'sha256',
    ];

    protected $casts = [
        'submission_id' => 'integer',
        'form_id' => 'integer',
        'size' => 'integer',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'field_key' => $this->field_key,
            'name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'is_image' => $this->isImage(),
        ];
    }
}
