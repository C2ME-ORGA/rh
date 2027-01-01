<?php

namespace App\Shared\Storage\Models;

use App\Shared\Storage\Enums\FileSecurityStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property string $id
 * @property string $document_id
 * @property int $version_number
 * @property string $file_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $storage_key
 * @property string $checksum
 * @property FileSecurityStatus $security_status
 * @property \DateTimeImmutable|null $security_checked_at
 * @property \DateTimeImmutable $created_at
 * @property-read StorageDocument|null $document
 */
#[Fillable([
    'id',
    'document_id',
    'version_number',
    'file_name',
    'mime_type',
    'size_bytes',
    'storage_key',
    'checksum',
    'security_status',
    'security_checked_at',
    'created_at',
])]
#[Hidden([
    'storage_key',
])]
final class StorageDocumentVersion extends Model
{
    protected $table = 'storage_document_versions';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'security_status' => FileSecurityStatus::class,
            'security_checked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StorageDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StorageDocument::class, 'document_id');
    }

    public function delete(): never
    {
        throw new LogicException('Une version documentaire de stockage ne peut pas être supprimée physiquement.');
    }
}
