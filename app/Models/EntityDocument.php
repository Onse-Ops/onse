<?php

namespace App\Models;

use App\Enums\EntityDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company record (certificate of incorporation, articles, extracts…). The
 * file is encrypted at rest; write through App\Holding\EntityDocuments.
 *
 * @property int $id
 * @property int $entity_id
 * @property EntityDocumentType $type
 * @property string|null $title
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $uploaded_by_id
 * @property CarbonImmutable|null $expiry_reminded_at
 * @property CarbonImmutable $created_at
 */
class EntityDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => EntityDocumentType::class,
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'expiry_reminded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /** The title, or the type's name when none was given. */
    public function displayName(): string
    {
        return $this->title ?: $this->type->label();
    }
}
