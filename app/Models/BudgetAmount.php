<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $budget_version_id
 * @property int $entity_id
 * @property int $pnl_line_id
 * @property CarbonImmutable $month
 * @property string $amount income or cost as a positive number, functional currency
 */
class BudgetAmount extends Model
{
    protected $fillable = ['budget_version_id', 'entity_id', 'pnl_line_id', 'month', 'amount'];

    protected function casts(): array
    {
        return ['month' => 'date', 'amount' => 'decimal:18'];
    }

    /** @return BelongsTo<PnlLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PnlLine::class, 'pnl_line_id');
    }
}
