<?php

namespace Tests\Feature\Household;

use App\Modules\Edition;
use App\Support\Locales;
use App\Support\Translations;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/**
 * A family reads "payee" and "income and spending", not "counterparty" and
 * "P&L" (lang/household). A new text with a business word on a screen of the
 * household edition fails here: give it its own wording in lang/household, or,
 * if only a business sees it, add it to the lists below.
 */
class HouseholdWordingTest extends HouseholdTestCase
{
    /** Words that don't belong, per language. */
    private const BUSINESS = [
        'en' => '/\b(entity|entities|company|companies|counterpart(y|ies)|P&L|EBITDA|intercompany|holding|revenue|vendors?|suppliers?|subsidiar(y|ies)|legal)\b/iu',
        'uk' => '/компан|контрагент|юрособ|юридичн|холдинг|внутрішньогруп|EBITDA|P&L|постачальник/iu',
        'ru' => '/компан|контрагент|юрлиц|юридическ|холдинг|внутригрупп|EBITDA|P&L|поставщик/iu',
        'pt' => '/empresa|\bentidade|contraparte|holding|intragrupo|EBITDA|P&L|DRE\b|fornecedor(?! (de identidade|Authentik))/iu',
    ];

    /** Screens and code of modules a household starts without, and tools for programs. */
    private const ELSEWHERE = [
        '#/js/(routes|actions|wayfinder)/#', '#\.test\.#',
        '#/js/pages/(payroll|equity|compliance|sign|portal)/#', '#/js/pages/people/(agreements|templates|calendar)#', '#/js/pages/finance/(invoices|bills|rules|periods|tax)#',
        '#/js/pages/(holding/structure|pnl/structure|finance/chart)#', '#/js/components/(compliance|agreements|payroll|equity|invoices|invoicing|sign)/#',
        '#/js/components/holding/(officer|ownership)#', '#/js/components/people/#',
        '#/app/(Payroll|People|Compliance|Equity|Invoicing|Mcp)/#', '#/app/Ledger/Rules/#', '#/app/Http/Controllers/(Payroll|People|Compliance|Equity|PortalController)#',
        '#/app/Actions/Holding/SaveOwnership#', '#/app/Enums/OfficerRole#',
        '#/app/Notifications/(Compliance|Signature|Payslip|Agreement|Invoice)#',
    ];

    /** Single texts of such modules inside shared files. */
    private const TEXTS = [
        // Settings → Modules describes what these business parts are for.
        'Who owns each company and who runs it: shareholdings, directors, groups and the structure chart.',
        'Contracts with people and counterparties, from templates or PDFs, signed online.',
        'Nobody is reminded about expiring documents, and directors without another role lose access to their company.',
        'Sales invoices, credit notes and bills, with VAT.',
        'Sign agreements for the company',
        'Company papers (KYC)',
        // Agreements and employment: cards left out while those are off.
        'Used in agreements of this entity as {{entity.governing_law}} and {{entity.courts}}. Without a governing law, the country of incorporation is used.',
        'New people start with an engagement in one of your entities.',
    ];

    /** @return list<string> */
    private function texts(): array
    {
        $texts = [];
        foreach ([...File::allFiles(resource_path('js')), ...File::allFiles(app_path()), ...File::allFiles(resource_path('views/pnl'))] as $file) {
            /** @var SplFileInfo $file */
            if (array_filter(self::ELSEWHERE, fn (string $p) => preg_match($p, $file->getPathname()) === 1) !== []) {
                continue;
            }
            $source = $file->getContents();
            preg_match_all('/(?:\bt|__)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $source, $calls);
            $texts = [...$texts, ...$calls[2]];
            if (str_contains($file->getPathname(), '/js/pages/')) {
                preg_match_all('/\b(?:title|description):\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', $source, $layout);
                $texts = [...$texts, ...$layout[2]];
            }
        }

        return array_values(array_diff(array_unique(array_map(stripslashes(...), $texts)), self::TEXTS));
    }

    /** @return array<string, string> */
    private function wording(string $locale): array
    {
        return json_decode(File::get(Edition::Household->wording()."/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_no_business_word_is_left_on_a_household_screen(): void
    {
        $texts = $this->texts();
        $this->assertGreaterThan(1000, count($texts));
        foreach (Locales::supported() as $locale) {
            $said = Translations::forLocale($locale);
            $left = [];
            foreach ($texts as $text) {
                // Placeholders (:entity) are replaced before anyone reads them.
                $shown = (string) preg_replace('/:[a-z_]+/i', '', $said[$text] ?? $text);
                if (preg_match(self::BUSINESS[$locale], $shown) === 1) {
                    $left[] = "{$text} → {$shown}";
                }
            }
            $this->assertSame([], $left, $locale.":\n".implode("\n", $left));
        }
    }

    public function test_every_replaced_text_exists_in_every_language_with_its_placeholders(): void
    {
        $keys = array_keys($this->wording('en'));
        $app = json_decode(File::get(lang_path('uk.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], array_values(array_diff($keys, array_keys($app))), 'replaced, but no longer said by the app');

        foreach (Locales::supported() as $locale) {
            $wording = $this->wording($locale);
            $this->assertSame($keys, array_keys($wording), $locale);
            foreach ($wording as $key => $text) {
                $this->assertNotSame('', trim($text), "{$locale}: {$key}");
                preg_match_all('/:[a-z_]+/i', $key, $wanted);
                preg_match_all('/:[a-z_]+/i', $text, $kept);
                $this->assertEqualsCanonicalizing(array_unique($wanted[0]), array_unique($kept[0]), "{$locale}: {$key}");
            }
        }
        $this->assertSame([], array_diff(array_map(fn (SplFileInfo $f) => $f->getFilenameWithoutExtension(), File::files(Edition::Household->wording())), Locales::supported()));
    }

    public function test_the_backend_and_the_screens_say_the_same(): void
    {
        foreach (Locales::supported() as $locale) {
            foreach ($this->wording($locale) as $key => $text) {
                $this->assertSame($text, __($key, [], $locale), "{$locale}: {$key}");
            }
        }
        // What has no wording of its own stays as it was.
        $this->assertSame('Transactions', __('Transactions', [], 'en'));
        $this->assertSame('Операції', __('Transactions', [], 'uk'));

        $owner = $this->theOwner();
        $this->assertSame('Payee', $this->actingAs($owner)->get(route('holding.entities.index'))->inertiaProps('translations')['Counterparty']);
        $owner->forceFill(['locale' => 'uk'])->save();
        $this->assertSame('Отримувач', $this->actingAs($owner->fresh())->get(route('holding.entities.index'))->inertiaProps('translations')['Counterparty']);
    }
}
