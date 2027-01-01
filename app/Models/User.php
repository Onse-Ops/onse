<?php

namespace App\Models;

use App\Authorization\UserAccess;
use App\Enums\RoleSource;
use App\Enums\SystemRole;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property CarbonImmutable|null $email_verified_at
 * @property string|null $password
 * @property bool $is_active
 * @property string $locale
 * @property CarbonImmutable|null $payments_digest_on the last day they got it
 * @property string|null $authentik_sub
 * @property string $kind person | integration (a service user that cannot sign in)
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonImmutable|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'is_active', 'locale'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'authentik_sub'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, LogsActivity, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    private ?UserAccess $resolvedAccess = null;

    /**
     * Mirror the column defaults so a freshly created model (not re-read
     * from the database) is active, not "null = inactive".
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'locale' => 'en',
        'kind' => 'person',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'payments_digest_on' => 'immutable_date',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('admin')
            ->logOnly(['name', 'email', 'is_active', 'locale', 'authentik_sub'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /** @return HasOne<Person, $this> */
    public function person(): HasOne
    {
        return $this->hasOne(Person::class);
    }

    /** @return HasOne<Integration, $this> */
    public function integration(): HasOne
    {
        return $this->hasOne(Integration::class);
    }

    /** The service user of an API integration: never signs in, gets no mail. */
    public function isIntegration(): bool
    {
        return $this->kind === 'integration';
    }

    /**
     * People with accounts (not integration service users).
     *
     * @param  Builder<User>  $query
     */
    public function scopeHumans(Builder $query): void
    {
        $query->where('kind', 'person');
    }

    public function routeNotificationForMail(): ?string
    {
        return $this->isIntegration() ? null : $this->email;
    }

    /** @return HasMany<RoleAssignment, $this> */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * Resolved permissions, memoised for the lifetime of this model instance.
     */
    public function access(): UserAccess
    {
        return $this->resolvedAccess ??= UserAccess::for($this);
    }

    public function flushAccess(): void
    {
        $this->resolvedAccess = null;
    }

    public function isSsoLinked(): bool
    {
        return $this->authentik_sub !== null;
    }

    public function hasLocalPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * Users holding the owner role globally.
     *
     * @param  Builder<User>  $query
     */
    public function scopeOwners(Builder $query): void
    {
        $query->whereHas('roleAssignments', function (Builder $q) {
            $q->whereNull('entity_id')->whereHas('role', fn (Builder $r) => $r->where('name', SystemRole::Owner->value));
        });
    }

    /**
     * Has the owner role, even while deactivated: access() says nobody
     * inactive is an owner, which must not open the account to others.
     */
    public function holdsOwnerRole(): bool
    {
        return User::query()->owners()->whereKey($this->id)->exists();
    }

    /**
     * Grant a role (idempotent).
     */
    public function assignRole(Role|SystemRole|string $role, Entity|int|null $entity = null, RoleSource $source = RoleSource::Manual): RoleAssignment
    {
        $role = $role instanceof Role ? $role : Role::findByName($role);
        abort_if($role === null, 500, 'Unknown role.');

        $assignment = $this->roleAssignments()->firstOrCreate([
            'role_id' => $role->id,
            'entity_id' => $entity instanceof Entity ? $entity->id : $entity,
            'source' => $source,
        ]);

        $this->flushAccess();

        return $assignment;
    }
}
