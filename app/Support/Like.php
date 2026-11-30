<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Case-insensitive "contains" search that treats %, _ and \ in user input
 * literally (they are LIKE wildcards otherwise).
 */
final class Like
{
    public static function pattern(string $term): string
    {
        return '%'.addcslashes(mb_strtolower($term), '\\%_').'%';
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  EloquentBuilder<TModel>|QueryBuilder  $query
     * @param  literal-string  $column  a plain column name from code, never user input
     */
    public static function orWhereContains(EloquentBuilder|QueryBuilder $query, string $column, string $term): void
    {
        $query->orWhereRaw("lower({$column}) like ? escape '\\'", [self::pattern($term)]);
    }
}
