<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * How to book one kind of operation: the fields its form asks for and the
 * lines they become. Write through App\Ledger\Rules\PostingRules.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 * @property string|null $approval_limit entries above it need a second person (0 = always)
 * @property int $version the current one
 * @property int|null $created_by
 */
class PostingRule extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'name', 'description', 'is_active', 'approval_limit', 'version'];

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'approval_limit' => 'decimal:18', 'version' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return HasMany<PostingRuleVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PostingRuleVersion::class)->orderByDesc('version');
    }

    /** @return BelongsToMany<User, $this> */
    public function sharedWith(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'posting_rule_user');
    }

    public function current(): PostingRuleVersion
    {
        return $this->versions()->where('version', $this->version)->firstOrFail();
    }
}
