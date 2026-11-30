<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $money_account_id
 * @property string $file_name
 * @property array<string, mixed> $mapping
 * @property int $rows_count
 * @property int $duplicates_count
 * @property int|null $created_by
 */
class BankImport extends Model
{
    protected $fillable = ['money_account_id', 'file_name', 'mapping', 'rows_count', 'duplicates_count', 'created_by'];

    protected function casts(): array
    {
        return ['mapping' => 'array'];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return HasMany<BankImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(BankImportRow::class);
    }
}
