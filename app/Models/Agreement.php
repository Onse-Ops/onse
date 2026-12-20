<?php

namespace App\Models;

use App\Enums\AgreementStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $entity_id
 * @property int|null $person_id the person this agreement is with; null for a counterparty agreement
 * @property int|null $counterparty_id the vendor / customer company this agreement is with; null for a person agreement
 * @property int|null $engagement_id
 * @property int|null $compensation_id
 * @property int|null $template_id
 * @property string $type a DocumentType key
 * @property string $title
 * @property CarbonImmutable|null $effective_date
 * @property CarbonImmutable|null $expiry_date
 * @property bool $auto_renew
 * @property AgreementStatus $status
 * @property bool $sequential
 * @property string|null $body_html
 * @property array{values?: array<string, list<string>>, linked?: bool}|null $filled_sensitive identifying values filled into the body (escaped as they appear) and whether it was filled from the engagement / pay; never sent to the client
 * @property string|null $document_path
 * @property string|null $document_sha256
 * @property string|null $signed_path
 * @property string|null $signed_sha256
 * @property string|null $disk
 * @property string|null $void_reason
 * @property int|null $created_by
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $expiry_reminded_at
 * @property CarbonImmutable|null $signed_on signed outside Onse on this date (recorded from an uploaded copy)
 * @property int|null $recorded_by
 * @property array<string, string>|null $fields values for the template's {{fill.*}} fields
 * @property list<array{signer: int, kind: string, page: int, x: float, y: float, w: float, h: float}>|null $placements signature boxes on an uploaded PDF (SignaturePlacements)
 * @property bool $stamped the signed file is the upload with the signatures stamped in, plus the certificate
 */
class Agreement extends Model
{
    use LogsActivity;

    /** @var list<string> */
    protected static array $recordEvents = ['updated', 'deleted'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('people')
            // Status moves are logged as their own events (sent, signed, voided).
            ->logOnly(['title', 'type', 'counterparty_id', 'effective_date', 'expiry_date', 'auto_renew', 'engagement_id', 'compensation_id', 'template_id'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $fillable = ['entity_id', 'person_id', 'counterparty_id', 'engagement_id', 'compensation_id', 'template_id', 'type', 'title', 'effective_date', 'expiry_date', 'auto_renew', 'sequential', 'body_html', 'fields', 'created_by'];

    protected $attributes = ['status' => 'draft', 'sequential' => true, 'auto_renew' => false];

    protected $hidden = ['filled_sensitive'];

    protected function casts(): array
    {
        return [
            'status' => AgreementStatus::class,
            'effective_date' => 'date',
            'expiry_date' => 'date',
            'auto_renew' => 'boolean',
            'sequential' => 'boolean',
            'placements' => 'array',
            'stamped' => 'boolean',
            'sent_at' => 'datetime',
            'completed_at' => 'datetime',
            'signed_on' => 'date',
            'expiry_reminded_at' => 'datetime',
            'fields' => 'array',
            'filled_sensitive' => 'encrypted:array',
        ];
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /** With a counterparty (a company), not a person: no portal, no personal merge fields. */
    public function isWithCounterparty(): bool
    {
        return $this->counterparty_id !== null;
    }

    /** Who the agreement is with: the person's display name or the counterparty's name. */
    public function partyName(): string
    {
        if ($this->counterparty_id !== null) {
            return (string) $this->counterparty?->name;
        }

        return (string) $this->person?->displayName();
    }

    /** @return BelongsTo<Engagement, $this> */
    public function engagement(): BelongsTo
    {
        return $this->belongsTo(Engagement::class);
    }

    /** @return BelongsTo<Compensation, $this> */
    public function compensation(): BelongsTo
    {
        return $this->belongsTo(Compensation::class);
    }

    /** @return HasMany<AgreementSigner, $this> */
    public function signers(): HasMany
    {
        return $this->hasMany(AgreementSigner::class)->orderBy('position');
    }

    /** @return HasMany<SignatureEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SignatureEvent::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** Signed outside Onse and recorded from an uploaded copy. */
    public function isRecorded(): bool
    {
        return $this->signed_on !== null;
    }

    public function isGenerated(): bool
    {
        return $this->body_html !== null;
    }

    /**
     * Copies filed in the counterparty's documents (counterparty agreements).
     *
     * @return HasMany<CounterpartyDocument, $this>
     */
    public function filedCopies(): HasMany
    {
        return $this->hasMany(CounterpartyDocument::class);
    }
}
