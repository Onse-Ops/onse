<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only: events are never updated or deleted.
 *
 * @property int $id
 * @property int $agreement_id
 * @property int|null $agreement_signer_id
 * @property string $event
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $document_sha256
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable $created_at
 */
class SignatureEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['agreement_id', 'agreement_signer_id', 'event', 'ip', 'user_agent', 'document_sha256', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Signature events are append-only.'));
        static::deleting(fn () => throw new LogicException('Signature events are append-only.'));
    }

    /** @return BelongsTo<AgreementSigner, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(AgreementSigner::class, 'agreement_signer_id');
    }
}
