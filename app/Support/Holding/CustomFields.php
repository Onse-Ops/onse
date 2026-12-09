<?php

namespace App\Support\Holding;

use App\Enums\EntityFieldType;
use App\Models\Entity;
use App\Models\EntityField;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Custom company fields: definitions (Settings → Company fields) and their
 * values on each entity (`entities.custom_fields`, keyed by field id).
 */
final class CustomFields
{
    /** @return Collection<int, EntityField> */
    public static function all(): Collection
    {
        return EntityField::query()->ordered()->get();
    }

    /** @return list<array{id: int, label: string, type: string, options: list<string>}> */
    public static function definitions(): array
    {
        return array_values(self::all()->map(fn (EntityField $f) => [
            'id' => $f->id,
            'label' => $f->label,
            'type' => $f->type->value,
            'options' => $f->options ?? [],
        ])->all());
    }

    /**
     * Validation rules for `custom_fields.{id}` from the current definitions.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $rules = ['custom_fields' => ['nullable', 'array']];
        foreach (self::all() as $field) {
            $rules['custom_fields.'.$field->id] = ['nullable', ...match ($field->type) {
                EntityFieldType::Text => ['string', 'max:255'],
                EntityFieldType::LongText => ['string', 'max:5000'],
                EntityFieldType::Number => ['numeric', 'max:1e15', 'min:-1e15'],
                EntityFieldType::Date => ['date_format:Y-m-d'],
                EntityFieldType::Url => ['url:http,https', 'max:255'],
                EntityFieldType::Select => [Rule::in($field->options ?? [])],
                EntityFieldType::YesNo => ['boolean'],
            }];
        }

        return $rules;
    }

    /**
     * Values to store: known fields only, empty ones dropped, kinds normalised.
     *
     * @param  array<array-key, mixed>|null  $input
     * @return array<int, string|bool>|null JSON object keys once stored
     */
    public static function clean(?array $input): ?array
    {
        $values = [];
        foreach (self::all() as $field) {
            $value = $input[$field->id] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $values[$field->id] = $field->type === EntityFieldType::YesNo
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : trim((string) $value);
        }

        return $values === [] ? null : $values;
    }

    /**
     * The entity's values for the fields that exist now, in field order.
     *
     * @return list<array{id: int, label: string, type: string, value: string|bool|null}>
     */
    public static function present(Entity $entity): array
    {
        $stored = $entity->custom_fields ?? [];

        return array_values(self::all()->map(fn (EntityField $f) => [
            'id' => $f->id,
            'label' => $f->label,
            'type' => $f->type->value,
            'value' => self::scalar($stored[$f->id] ?? null),
        ])->all());
    }

    private static function scalar(mixed $value): string|bool|null
    {
        return is_bool($value) || $value === null ? $value : (is_scalar($value) ? (string) $value : null);
    }
}
