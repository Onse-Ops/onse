<?php

namespace App\Models;

use App\Enums\Permission;
use App\People\PayoutSeal;
use Carbon\CarbonImmutable;
use Database\Factories\PersonFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A natural person: shareholder, officer and (from Phase 4) employee.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $legal_name
 * @property string|null $preferred_name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $citizenship
 * @property string|null $date_of_birth Y-m-d, encrypted at rest
 * @property string|null $tax_id encrypted at rest
 * @property string|null $address encrypted at rest
 * @property string|null $tax_residency ISO country
 * @property string|null $emergency_contact encrypted at rest
 * @property CarbonImmutable|null $profile_completed_at the person finished the profile wizard
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property array<string, string|null>|null $payout_details encrypted
 * @property array<string, string|null>|null $payout_pending encrypted
 * @property CarbonImmutable|null $payout_pending_at
 * @property string|null $payout_seal
 * @property string|null $payout_pending_seal
 * @property bool $share_birthday colleagues may see the day and month
 * @property-read int|null $active_roles_count  withCount alias
 * @property-read int|null $active_shareholdings_count  withCount alias
 * @property-read int|null $active_engagements_count  withCount alias
 */
class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory, LogsActivity;

    protected $table = 'persons';

    protected $fillable = [
        'legal_name', 'preferred_name', 'email', 'phone', 'citizenship',
        'date_of_birth', 'tax_id', 'address', 'notes', 'tax_residency', 'emergency_contact',
    ];

    /** Personal identifiers: never logged in clear, never sent without people.manage. */
    public const SENSITIVE = ['date_of_birth', 'tax_id', 'address', 'emergency_contact', 'payout_details'];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'encrypted',
            'tax_id' => 'encrypted',
            'address' => 'encrypted',
            'emergency_contact' => 'encrypted',
            'profile_completed_at' => 'datetime',
            'payout_details' => 'encrypted:array',
            'payout_pending' => 'encrypted:array',
            'payout_pending_at' => 'datetime',
            'archived_at' => 'datetime',
            'share_birthday' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The app is the only writer of payout details: seal whatever it saves,
        // so a value changed or moved outside it shows (PayoutSeal).
        static::saved(function (Person $person) {
            $seals = [];
            if ($person->wasChanged('payout_details') || ($person->wasRecentlyCreated && $person->payout_details !== null)) {
                $seals['payout_seal'] = PayoutSeal::sign($person->id, $person->payout_details);
            }
            if ($person->wasChanged('payout_pending') || ($person->wasRecentlyCreated && $person->payout_pending !== null)) {
                $seals['payout_pending_seal'] = PayoutSeal::sign($person->id, $person->payout_pending);
            }
            if ($seals !== []) {
                $person->forceFill($seals)->saveQuietly();
            }
        });

        // Sensitive fields are left out of the normal change log (their values
        // must not be copied in clear), so record *that* they changed.
        static::updated(function (Person $person) {
            $changed = array_values(array_filter(self::SENSITIVE, fn (string $field) => $person->wasChanged($field)));

            if ($changed !== []) {
                activity('admin')->performedOn($person)->event('sensitive_updated')
                    ->withProperties(['fields' => $changed])
                    ->log('sensitive_updated');
            }
        });
    }

    /**
     * Seal the payout details as they are now. For the places that write them
     * (submit, approve): saving the same value again isn't a change, so the
     * saved() hook alone would leave an outdated seal in place.
     */
    public function sealPayout(): void
    {
        $this->payout_seal = PayoutSeal::sign($this->id, $this->payout_details);
        $this->payout_pending_seal = PayoutSeal::sign($this->id, $this->payout_pending);
    }

    /** Approved payout details are as the app saved them for this person. */
    public function payoutIntact(): bool
    {
        return PayoutSeal::valid($this->id, $this->payout_details, $this->payout_seal);
    }

    /** The requested change is as the person submitted it. */
    public function payoutPendingIntact(): bool
    {
        return PayoutSeal::valid($this->id, $this->payout_pending, $this->payout_pending_seal);
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Sensitive fields: values never logged; see booted() for the marker.
        return LogOptions::defaults()
            ->useLogName('people')
            ->logOnly(['legal_name', 'preferred_name', 'email', 'phone', 'citizenship', 'tax_residency', 'user_id', 'archived_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    public function displayName(): string
    {
        return $this->preferred_name ?: $this->legal_name;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<EntityOfficer, $this> */
    public function officerRoles(): HasMany
    {
        return $this->hasMany(EntityOfficer::class);
    }

    /** @return HasMany<Engagement, $this> */
    public function engagements(): HasMany
    {
        return $this->hasMany(Engagement::class)->orderByDesc('start_date');
    }

    /** @return HasMany<PersonDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(PersonDocument::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /** @return HasMany<EntityOwnership, $this> */
    public function shareholdings(): HasMany
    {
        return $this->hasMany(EntityOwnership::class, 'owner_person_id');
    }

    /**
     * @param  Builder<Person>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Persons connected to an entity (current or past officer or owner).
     *
     * @param  Builder<Person>  $query
     */
    public function scopeRelatedToEntity(Builder $query, int $entityId): void
    {
        $this->scopeRelatedToEntities($query, [$entityId]);
    }

    /**
     * Persons connected to any of the entities (engagement, officer, owner).
     *
     * @param  Builder<Person>  $query
     * @param  list<int>  $entityIds
     */
    public function scopeRelatedToEntities(Builder $query, array $entityIds): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereHas('engagements', fn (Builder $o) => $o->whereIn('entity_id', $entityIds))
            ->orWhereHas('officerRoles', fn (Builder $o) => $o->whereIn('entity_id', $entityIds))
            ->orWhereHas('shareholdings', fn (Builder $o) => $o->whereIn('entity_id', $entityIds)));
    }

    /**
     * Persons a user may see with $permission: everyone with a global grant,
     * else those connected to entities the user holds it in.
     *
     * @param  Builder<Person>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, Permission $permission): void
    {
        $ids = $user->access()->entityIdsWith($permission);

        if ($ids !== null) {
            $this->scopeRelatedToEntities($query, $ids);
        }
    }

    public function isReferenced(): bool
    {
        return $this->officerRoles()->exists() || $this->shareholdings()->exists() || $this->engagements()->exists()
            || Agreement::query()->where('person_id', $this->id)->exists()
            || AgreementSigner::query()->where('person_id', $this->id)->exists();
    }

    /**
     * Entities this person is connected to.
     *
     * @return list<int>
     */
    public function relatedEntityIds(): array
    {
        return array_values(array_unique(array_map('intval', [
            ...$this->engagements()->pluck('entity_id')->all(),
            ...$this->officerRoles()->pluck('entity_id')->all(),
            ...$this->shareholdings()->pluck('entity_id')->all(),
        ])));
    }
}
