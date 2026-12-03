<?php

namespace App\Invoicing;

use App\Enums\TaxKind;
use App\Models\Entity;
use App\Models\TaxRate;
use Illuminate\Support\Facades\DB;

/**
 * The usual tax rates of a company's country (config/tax_presets.php), to add
 * in one click. Starting points to check with the accountant, not advice.
 */
final class TaxPresets
{
    public static function isEu(?string $country): bool
    {
        return $country !== null && array_key_exists(strtoupper($country), (array) config('tax_presets.eu'));
    }

    /** @return list<string> */
    public static function euCountries(): array
    {
        return array_keys((array) config('tax_presets.eu'));
    }

    /**
     * @return list<array{name: string, rate: string, kind: TaxKind, note: string|null}>
     */
    public static function for(?string $country): array
    {
        $country = strtoupper((string) $country);
        $notes = (array) config('tax_presets.notes');
        $eu = (array) config('tax_presets.eu');
        $other = (array) config('tax_presets.other');

        if (isset($eu[$country])) {
            $rate = self::rate($eu[$country]);

            return [
                ['name' => "VAT {$rate}%", 'rate' => $rate, 'kind' => TaxKind::Standard, 'note' => null],
                ['name' => 'Reverse charge (EU B2B)', 'rate' => $rate, 'kind' => TaxKind::ReverseCharge, 'note' => $notes['eu_reverse_charge']],
                ['name' => 'Outside the EU', 'rate' => '0', 'kind' => TaxKind::OutOfScope, 'note' => $notes['eu_outside']],
                ['name' => 'VAT exempt', 'rate' => '0', 'kind' => TaxKind::Exempt, 'note' => str_replace(':tax', 'VAT', $notes['exempt'])],
            ];
        }

        if (isset($other[$country])) {
            [$tax, $rate] = $other[$country];
            $rate = self::rate($rate);

            return [
                ['name' => "{$tax} {$rate}%", 'rate' => $rate, 'kind' => TaxKind::Standard, 'note' => null],
                ['name' => 'Reverse charge', 'rate' => $rate, 'kind' => TaxKind::ReverseCharge, 'note' => $notes['reverse_charge']],
                ['name' => "Outside the scope of {$tax}", 'rate' => '0', 'kind' => TaxKind::OutOfScope, 'note' => str_replace(':tax', $tax, $notes['outside'])],
                ['name' => "{$tax} exempt", 'rate' => '0', 'kind' => TaxKind::Exempt, 'note' => str_replace(':tax', $tax, $notes['exempt'])],
            ];
        }

        // The US (sales tax is per state, added by hand) and offshore jurisdictions.
        return [
            ['name' => $country === 'US' ? 'No sales tax' : 'No tax', 'rate' => '0', 'kind' => TaxKind::OutOfScope, 'note' => null],
        ];
    }

    /**
     * Add the presets the company does not have yet (matched by name).
     *
     * @return int how many were added
     */
    public static function install(Entity $entity): int
    {
        return DB::transaction(function () use ($entity) {
            $have = TaxRate::query()->where('entity_id', $entity->id)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
            $added = 0;
            foreach (self::for($entity->country) as $preset) {
                if (in_array(mb_strtolower($preset['name']), $have, true)) {
                    continue;
                }
                TaxRate::query()->create(['entity_id' => $entity->id, ...$preset]);
                $added++;
            }

            return $added;
        });
    }

    /** 25.5 → "25.5", 20 → "20" (config values are short literals). */
    private static function rate(int|float|string $rate): string
    {
        return (string) $rate;
    }
}
