<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $agreement_id
 * @property int $position
 * @property string $role employee (the agreement's person) | company (for our entity) | counterparty (for the other company, typed name + email)
 * @property int|null $person_id
 * @property int|null $user_id
 * @property string $name
 * @property string|null $email null only for a signer who signed outside Onse
 * @property bool $signed_outside already signed the uploaded PDF elsewhere: recorded on send, never invited
 * @property string $status waiting | pending | signed | declined
 * @property string|null $token_hash
 * @property string|null $otp_hash
 * @property CarbonImmutable|null $otp_expires_at
 * @property int $otp_attempts
 * @property CarbonImmutable|null $viewed_at
 * @property CarbonImmutable|null $signed_at
 * @property string|null $signature_type
 * @property string|null $signature_image
 * @property string|null $typed_name
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $declined_reason
 * @property CarbonImmutable|null $reminded_at
 */
class AgreementSigner extends Model
{
    protected $fillable = ['agreement_id', 'position', 'role', 'person_id', 'user_id', 'name', 'email', 'signed_outside'];

    protected $attributes = ['status' => 'waiting', 'otp_attempts' => 0];

    protected $hidden = ['token_hash', 'otp_hash', 'signature_image'];

    protected function casts(): array
    {
        return [
            'otp_expires_at' => 'datetime',
            'viewed_at' => 'datetime',
            'signed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'otp_attempts' => 'integer',
            'signed_outside' => 'boolean',
        ];
    }

    /** @return BelongsTo<Agreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
