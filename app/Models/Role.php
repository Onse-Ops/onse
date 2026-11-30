<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\SystemRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $name
 * @property string $label
 * @property string|null $description
 * @property bool $is_system
 */
class Role extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'label', 'description', 'is_system'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('rbac')->logOnly(['name', 'label', 'description'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return HasMany<RoleAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    public function isOwner(): bool
    {
        return $this->name === SystemRole::Owner->value;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        /** @var list<string> */
        return DB::table('role_permissions')->where('role_id', $this->id)->orderBy('permission')->pluck('permission')->all();
    }

    /**
     * Replace the role's permission grants. Unknown permission names are
     * dropped; the owner role never stores grants (it implies all of them).
     *
     * @param  list<string>  $permissions
     */
    public function syncPermissions(array $permissions): void
    {
        $permissions = $this->isOwner() ? [] : array_values(array_intersect(Permission::values(), $permissions));

        DB::transaction(function () use ($permissions) {
            DB::table('role_permissions')->where('role_id', $this->id)->delete();
            DB::table('role_permissions')->insert(array_map(
                fn (string $permission) => ['role_id' => $this->id, 'permission' => $permission],
                $permissions,
            ));
        });
    }

    public static function findByName(SystemRole|string $name): ?self
    {
        return self::query()->where('name', $name instanceof SystemRole ? $name->value : $name)->first();
    }
}
