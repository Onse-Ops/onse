<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Value of one unit of `currency_code` in EUR on `date`.
 *
 * @property int $id
 * @property CarbonImmutable $date
 * @property string $currency_code
 * @property string $eur_value
 * @property string $source
 * @property int|null $created_by
 */
class ExchangeRate extends Model
{
    use LogsActivity;

    protected $fillable = ['date', 'currency_code', 'eur_value', 'source', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'eur_value' => 'decimal:18'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Feeds write hundreds of rows a day; audit manual entries only.
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function shouldLogEvent(string $eventName): bool
    {
        return $this->source === 'manual';
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
