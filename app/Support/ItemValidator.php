<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Validation of one item of a bulk import (MCP tools, REST API). */
final class ItemValidator
{
    /**
     * Validate with Laravel rules; failures become field errors.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function validate(array $item, array $rules): array
    {
        foreach ($rules as $field => $r) {
            // Amounts, rates and dates arrive as text: refuse lists/objects early.
            if (! str_contains($field, '*') && is_array($item[$field] ?? null) && ! in_array('array', (array) $r, true)) {
                throw ValidationException::withMessages([$field => __('Give a single value.')]);
            }
        }

        return Validator::make($item, $rules)->validate();
    }
}
