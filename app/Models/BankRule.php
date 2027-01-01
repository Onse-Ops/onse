<?php

namespace App\Models;

use App\Banking\BankText;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * "When the bank's text has these words, it is this category and payee."
 * Written only through App\Banking\BankRules.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $direction in | out
 * @property string $text as typed
 * @property string $words as compared
 * @property int $category_id
 * @property int|null $counterparty_id
 * @property bool $auto_post
 * @property int|null $created_by
 */
class BankRule extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'direction', 'text', 'words', 'category_id', 'counterparty_id', 'auto_post', 'created_by'];

    protected $attributes = ['auto_post' => false];

    protected function casts(): array
    {
        return ['auto_post' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')
            ->logOnly(['entity_id', 'direction', 'text', 'category_id', 'counterparty_id', 'auto_post'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'category_id');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /** Whether a line of this rule's company fits it. */
    public function matches(BankImportRow $row): bool
    {
        return $this->direction === (BigDecimal::of($row->amount)->isNegative() ? 'out' : 'in')
            && BankText::has($row, $this->words);
    }
}
