<?php

namespace App\Documents;

use App\Models\DocumentType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * The one answer to "which document types are there": labels, what a picker
 * offers in each area and what a form accepts. Types are rows owners edit
 * (Settings → Document types); documents store the type's key.
 *
 * Areas: agreements with people; counterparty agreements and files (a signed
 * counterparty agreement is filed with its own type); company files.
 */
final class DocumentTypes
{
    public const PEOPLE = 'people';

    public const COUNTERPARTIES = 'counterparties';

    public const COMPANIES = 'companies';

    public const AREAS = [self::PEOPLE, self::COUNTERPARTIES, self::COMPANIES];

    /** The fallback for an upload without a type; it can be renamed, not removed. */
    public const OTHER = 'other';

    /** Tables whose `type` column holds a key. */
    private const USERS = ['agreements', 'agreement_templates', 'counterparty_documents', 'entity_documents'];

    private const CACHE = 'document-types';

    /** Types that came with Onse (the former enums): named by builtInLabel until renamed. */
    private const BUILT_IN = [
        'employment_contract', 'service_agreement', 'amendment', 'nda', 'ip_assignment', 'policy', 'equity_grant', 'termination',
        'contract', 'order', 'certificate', 'kyc',
        'incorporation', 'articles', 'register_extract', 'shareholders', 'resolution', 'licence', 'tax', 'bank',
        'home.lease', 'home.property', 'home.insurance', 'home.warranty', 'home.vehicle', 'home.identity', 'home.health', 'home.school', 'home.loan',
        self::OTHER,
    ];

    /** @return Collection<string, DocumentType> every type, archived too, by key */
    public static function all(): Collection
    {
        // A scoped binding: forgotten after each request and each queued job,
        // so a long-running worker sees renamed and added types.
        if (! app()->bound(self::CACHE)) {
            app()->scoped(self::CACHE, fn () => DocumentType::query()->get()->keyBy('key'));
        }

        /** @var Collection<string, DocumentType> */
        return app(self::CACHE);
    }

    public static function flush(): void
    {
        app()->forgetInstance(self::CACHE);
    }

    public static function label(string $key): string
    {
        return self::all()->get($key)?->label() ?? self::defaultLabel($key) ?? $key;
    }

    /**
     * Active types offered in any of the areas, sorted by name with "Other"
     * last; the `$keep` keys stay listed (a document keeps its archived type)
     * with `offered` false, so pickers show them only on the documents that
     * have them, never for new ones (the rule would refuse them).
     *
     * @param  string|list<string>  $areas
     * @param  string|array<string>|null  $keep
     * @return list<array{value: string, label: string, offered: bool}>
     */
    public static function options(string|array $areas, string|array|null $keep = null): array
    {
        $areas = (array) $areas;

        return array_values(self::offered($areas, $keep)
            ->sortBy(fn (DocumentType $t) => [$t->key === self::OTHER ? 1 : 0, mb_strtolower($t->label())])
            ->map(fn (DocumentType $t) => ['value' => $t->key, 'label' => $t->label(), 'offered' => self::isOffered($t, $areas)])
            ->all());
    }

    /**
     * @param  string|list<string>  $areas
     * @param  string|array<string>|null  $keep
     * @return list<string>
     */
    public static function keys(string|array $areas, string|array|null $keep = null): array
    {
        return array_values(self::offered($areas, $keep)->map(fn (DocumentType $t) => $t->key)->all());
    }

    /**
     * @param  string|list<string>  $areas
     * @param  string|array<string>|null  $keep
     */
    public static function rule(string|array $areas, string|array|null $keep = null): In
    {
        return Rule::in(self::keys($areas, $keep));
    }

    /** @return array<string, int> documents, agreements and templates per key */
    public static function usage(): array
    {
        $used = [];
        foreach (self::USERS as $table) {
            foreach (DB::table($table)->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type') as $key => $n) {
                $used[(string) $key] = ($used[(string) $key] ?? 0) + (int) $n;
            }
        }

        return $used;
    }

    public static function isUsed(string $key): bool
    {
        foreach (self::USERS as $table) {
            if (DB::table($table)->where('type', $key)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** The translated name of a built-in type; null for one an owner added. */
    public static function defaultLabel(string $key, ?string $locale = null): ?string
    {
        return in_array($key, self::BUILT_IN, true) ? self::builtInLabel($key, $locale) : null;
    }

    /** The name typed is a built-in type's default in any of our languages. */
    public static function isDefaultName(string $key, string $name): bool
    {
        foreach (array_keys((array) config('onse.locales')) as $locale) {
            if (mb_strtolower($name) === mb_strtolower((string) self::defaultLabel($key, (string) $locale))) {
                return true;
            }
        }

        return false;
    }

    public static function areaLabel(string $area): string
    {
        return match ($area) {
            self::PEOPLE => __('Agreements with people'),
            self::COUNTERPARTIES => __('Counterparties'),
            self::COMPANIES => __('Company documents'),
            default => $area,
        };
    }

    /**
     * @param  string|list<string>  $areas
     * @param  string|array<string>|null  $keep
     * @return Collection<string, DocumentType>
     */
    private static function offered(string|array $areas, string|array|null $keep): Collection
    {
        $areas = (array) $areas;
        $keep = (array) $keep;

        return self::all()->filter(fn (DocumentType $t) => in_array($t->key, $keep, true) || self::isOffered($t, $areas));
    }

    /** @param  list<string>  $areas */
    private static function isOffered(DocumentType $t, array $areas): bool
    {
        return $t->archived_at === null && array_filter($areas, fn (string $a) => $t->offeredIn($a)) !== [];
    }

    private static function builtInLabel(string $key, ?string $locale): string
    {
        return match ($key) {
            'employment_contract' => __('Employment contract', [], $locale),
            'service_agreement' => __('Service agreement', [], $locale),
            'amendment' => __('Amendment or addendum', [], $locale),
            'nda' => __('NDA', [], $locale),
            'ip_assignment' => __('IP assignment', [], $locale),
            'policy' => __('Policy acknowledgement', [], $locale),
            'equity_grant' => __('Equity grant', [], $locale),
            'termination' => __('Termination agreement', [], $locale),
            'contract' => __('Contract', [], $locale),
            'order' => __('Order or statement of work', [], $locale),
            'certificate' => __('Certificate or licence', [], $locale),
            'kyc' => __('Company papers (KYC)', [], $locale),
            'incorporation' => __('Certificate of incorporation', [], $locale),
            'articles' => __('Memorandum and articles', [], $locale),
            'register_extract' => __('Register extract', [], $locale),
            'shareholders' => __('Register of shareholders', [], $locale),
            'resolution' => __('Resolution or minutes', [], $locale),
            'licence' => __('Licence or permit', [], $locale),
            'tax' => __('Tax registration', [], $locale),
            'bank' => __('Bank document', [], $locale),
            'home.lease' => __('Lease', [], $locale),
            'home.property' => __('Property papers', [], $locale),
            'home.insurance' => __('Insurance policy', [], $locale),
            'home.warranty' => __('Warranty or receipt', [], $locale),
            'home.vehicle' => __('Vehicle papers', [], $locale),
            'home.identity' => __('Identity papers', [], $locale),
            'home.health' => __('Medical papers', [], $locale),
            'home.school' => __('School papers', [], $locale),
            'home.loan' => __('Loan or mortgage', [], $locale),
            default => __('Other document', [], $locale),
        };
    }
}
