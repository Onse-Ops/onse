<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rule's content as it was at one time; never changed once written.
 *
 * @property int $id
 * @property int $posting_rule_id
 * @property int $version
 * @property array{description: string, fields: list<array<string, mixed>>, lines: list<array<string, mixed>>} $definition
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 */
class PostingRuleVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['posting_rule_id', 'version', 'definition', 'created_by'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'version' => 'integer'];
    }

    /** @return BelongsTo<PostingRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(PostingRule::class, 'posting_rule_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
