<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code
 * @property string $name
 * @property string $kind fiat | crypto | stablecoin
 * @property int $decimals
 * @property string|null $feed_id
 * @property bool $is_active
 */
class Currency extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'name', 'kind', 'decimals', 'feed_id', 'is_active'];

    protected function casts(): array
    {
        return ['decimals' => 'integer', 'is_active' => 'boolean'];
    }

    /** @var array<string, int<0, max>> */
    private static array $decimalsCache = [];

    /** @var array<string, string> */
    private static array $kindCache = [];

    /** fiat | crypto | stablecoin (memoised per request). */
    public static function kindOf(string $code): string
    {
        return self::$kindCache[$code] ??= (string) (self::query()->whereKey($code)->value('kind') ?? 'fiat');
    }

    /**
     * Precision for amounts in this currency (cached per request).
     *
     * @return int<0, max>
     */
    public static function decimalsOf(string $code): int
    {
        return self::$decimalsCache[$code] ??= max(0, (int) (self::query()->whereKey($code)->value('decimals') ?? 2));
    }

    public static function flushCache(): void
    {
        self::$decimalsCache = [];
        self::$kindCache = [];
    }
}
