<?php

namespace App\Models;

use App\Enums\CounterpartyDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contract or other paper between one of our companies and a
 * counterparty. The file is encrypted at rest; write through
 * App\Counterparties\CounterpartyDocuments, decide access with
 * App\Counterparties\CounterpartyDocumentAccess.
 *
 * @property int $id
 * @property int $counterparty_id
 * @property int $entity_id
 * @property int|null $agreement_id the signed agreement this copy was filed from
 * @property CounterpartyDocumentType $type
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
class CounterpartyDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => CounterpartyDocumentType::class,
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'expiry_reminded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Agreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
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
