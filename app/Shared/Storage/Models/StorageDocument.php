<?php

namespace App\Shared\Storage\Models;

use App\Shared\Storage\Enums\DocumentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property string $id
 * @property DocumentStatus $status
 * @property string|null $current_version_id
 * @property int $version_count
 * @property \DateTimeImmutable $created_at
 * @property \DateTimeImmutable $updated_at
 * @property \DateTimeImmutable|null $deleted_at
 * @property-read StorageDocumentVersion|null $currentVersion
 * @property-read Collection<int, StorageDocumentVersion> $versions
 */
#[Fillable([
    'id',
    'status',
    'current_version_id',
    'version_count',
    'created_at',
    'updated_at',
    'deleted_at',
])]
final class StorageDocument extends Model
{
    protected $table = 'storage_documents';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DocumentStatus::class,
            'version_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<StorageDocumentVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(StorageDocumentVersion::class, 'document_id')
            ->orderBy('version_number');
    }

    /**
     * @return BelongsTo<StorageDocumentVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(StorageDocumentVersion::class, 'current_version_id');
    }

    public function delete(): never
    {
        throw new LogicException('Un document de stockage ne peut pas être supprimé physiquement.');
    }
}
