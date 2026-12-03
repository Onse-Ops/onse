<?php

namespace App\People;

use App\Enums\Permission;
use App\Enums\PersonDocumentType;
use App\Models\Agreement;
use App\Models\Compensation;
use App\Models\Currency;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Fills a template's {{merge.fields}} for one agreement. Values are HTML-
 * escaped; unknown fields are left visible so a typo is noticed in review.
 *
 * Besides the record fields, a template may ask for its own values with
 * {{fill.any_name}} (a project name, a place of signing…): the agreement form
 * shows an input for each, stored on the agreement (`fields`).
 */
final class AgreementRenderer
{
    /** Fields a template may use (shown as help in the template editor). */
    public const FIELDS = [
        'person.legal_name', 'person.preferred_name', 'person.email', 'person.address', 'person.tax_id', 'person.citizenship',
        'person.tax_residency', 'person.date_of_birth', 'person.id_document',
        'entity.name', 'entity.legal_name', 'entity.legal_form', 'entity.registration_number', 'entity.tax_id', 'entity.address', 'entity.country',
        'entity.governing_law', 'entity.courts',
        'engagement.title', 'engagement.department', 'engagement.start_date', 'engagement.end_date', 'engagement.probation_end', 'engagement.type',
        'compensation.amount', 'compensation.currency', 'compensation.period', 'compensation.effective_from',
        'agreement.title', 'agreement.effective_date', 'agreement.expiry_date', 'today',
    ];

    /** Merge fields holding personal identifiers (need people.manage). */
    public const SENSITIVE = ['person.address', 'person.tax_id', 'person.date_of_birth', 'person.id_document'];

    /** Merge fields holding pay (need compensation.view). */
    public const PAY = ['compensation.amount', 'compensation.currency', 'compensation.period', 'compensation.effective_from'];

    /** Withheld values that identify (a currency code or date alone does not). */
    private const IDENTIFYING = ['person.address', 'person.tax_id', 'person.date_of_birth', 'person.id_document', 'compensation.amount'];

    private const PATTERN = '/\{\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}\}/';

    /** Values typed on the agreement: {{fill.project_name}}. */
    public const FILL_PREFIX = 'fill.';

    /**
     * The {{fill.*}} names a template asks for, in order of appearance.
     *
     * @return list<string>
     */
    public static function fills(string $template): array
    {
        preg_match_all(self::PATTERN, $template, $m);

        return array_values(array_unique(array_map(
            fn (string $f) => substr($f, strlen(self::FILL_PREFIX)),
            array_filter($m[1], fn (string $f) => str_starts_with($f, self::FILL_PREFIX)),
        )));
    }

    /**
     * @param  list<string>  $withheld  fields the author may not see; left as typed
     */
    public function render(string $template, Agreement $agreement, array $withheld = []): string
    {
        $values = array_diff_key($this->values($agreement), array_flip($withheld));
        if ($agreement->compensation_id === null) {
            // No pay chosen: keep the pay fields visible, so the draft cannot be sent half-filled.
            $values = array_diff_key($values, array_flip(self::PAY));
        }

        // A field with no value yet (no tax ID on the profile, an ID without
        // its number…) stays as {{field}}: a contract must not quietly read
        // "under number ,". Sending refuses until it is filled or rewritten.
        return (string) preg_replace_callback(self::PATTERN, function (array $m) use ($values) {
            return array_key_exists($m[1], $values) && filled($values[$m[1]]) ? e((string) $values[$m[1]]) : $m[0];
        }, $template);
    }

    /**
     * Fields this user may not see in this agreement.
     *
     * @return list<string>
     */
    public static function withheldFor(User $user, Agreement $agreement): array
    {
        return [
            ...(PeopleAccess::can($user, $agreement->person, Permission::PeopleManage) ? [] : self::SENSITIVE),
            ...($user->can(Permission::CompensationView->value, $agreement->entity_id) ? [] : self::PAY),
        ];
    }

    /**
     * Known merge fields still unfilled in a body (unknown ones are typos the
     * reviewer sees, not data that is missing).
     *
     * @return list<string>
     */
    public function unresolved(string $body): array
    {
        preg_match_all(self::PATTERN, $body, $m);

        return array_values(array_unique(array_filter($m[1], fn (string $f) => in_array($f, self::FIELDS, true) || str_starts_with($f, self::FILL_PREFIX))));
    }

    /**
     * Render a template and remember the identifying values it filled in.
     *
     * @param  list<string>  $withheld
     */
    public function renderAndRecord(string $template, Agreement $agreement, array $withheld = []): string
    {
        $body = $this->render($template, $agreement, $withheld);
        $this->record($agreement, $body, linked: preg_match('/\{\{\s*(engagement|compensation)\./', $template) === 1);

        return $body;
    }

    /**
     * Remember (on the model, not saved) the identifying values this body now
     * holds, so it keeps being masked after the records change. Earlier
     * values are kept. `linked`: the text was filled from the engagement / pay
     * (null = keep what was known).
     */
    public function record(Agreement $agreement, string $body, ?bool $linked = null): void
    {
        $stored = $agreement->filled_sensitive ?? [];
        $values = $stored['values'] ?? [];
        foreach (array_intersect_key($this->values($agreement), array_flip(self::IDENTIFYING)) as $field => $value) {
            if (filled($value) && str_contains($body, e((string) $value))) {
                $values[$field] = array_values(array_unique([...($values[$field] ?? []), e((string) $value)]));
            }
        }
        $agreement->filled_sensitive = ['values' => $values, 'linked' => $linked ?? (bool) ($stored['linked'] ?? false)];
    }

    /**
     * The text was filled from the agreement's engagement or pay: changing
     * those would leave it describing the old ones. Agreements from before
     * this was recorded count when they came from a template.
     */
    public function filledFromLinks(Agreement $agreement): bool
    {
        return $agreement->filled_sensitive !== null
            ? (bool) ($agreement->filled_sensitive['linked'] ?? false)
            : $agreement->template_id !== null;
    }

    /**
     * Withheld values the stored body reveals (filled by someone with more
     * rights): what was filled in (recorded at render), the current values,
     * and - conservatively, as old bodies have nothing recorded - every pay
     * amount this person had in this entity.
     *
     * @param  list<string>  $withheld
     * @return array<string, list<string>> field => escaped values as they appear in the body
     */
    public function revealed(string $body, Agreement $agreement, array $withheld): array
    {
        $fields = array_values(array_intersect($withheld, self::IDENTIFYING));
        if ($fields === []) {
            return [];
        }

        $candidates = [];
        foreach ($agreement->filled_sensitive['values'] ?? [] as $field => $list) {
            $candidates[$field] = $list;
        }
        foreach (array_intersect_key($this->values($agreement), array_flip($fields)) as $field => $value) {
            if (filled($value)) {
                $candidates[$field][] = e((string) $value);
            }
        }
        if (in_array('compensation.amount', $fields, true)) {
            foreach ($this->pastAmounts($agreement) as $amount) {
                $candidates['compensation.amount'][] = e($amount);
            }
        }

        $found = [];
        foreach ($fields as $field) {
            foreach (array_unique($candidates[$field] ?? []) as $value) {
                if ($value !== '' && str_contains($body, $value)) {
                    $found[$field][] = $value;
                }
            }
        }

        return $found;
    }

    /**
     * The body as this viewer may see it: withheld values put back as their
     * merge fields.
     *
     * @param  list<string>  $withheld
     */
    public function mask(string $body, Agreement $agreement, array $withheld): string
    {
        $pairs = [];
        foreach ($this->revealed($body, $agreement, $withheld) as $field => $values) {
            foreach ($values as $value) {
                $pairs[$value] = '{{'.$field.'}}';
            }
        }

        // strtr replaces the longest match first.
        return $pairs === [] ? $body : strtr($body, $pairs);
    }

    /**
     * Every pay amount (as rendered) of this person's engagements in the
     * agreement's entity.
     *
     * @return list<string>
     */
    private function pastAmounts(Agreement $agreement): array
    {
        $amounts = Compensation::query()
            ->whereHas('engagement', fn ($q) => $q->where('person_id', $agreement->person_id)->where('entity_id', $agreement->entity_id))
            ->get(['amount', 'currency_code'])
            ->map(fn (Compensation $c) => $this->formatAmount(BigDecimal::of($c->amount), $c->currency_code))
            ->all();

        return array_values(array_unique($amounts));
    }

    /** @return array<string, string|null> */
    public function values(Agreement $agreement): array
    {
        $agreement->loadMissing(['person', 'entity', 'engagement', 'compensation']);
        $p = $agreement->person;
        $e = $agreement->entity;
        $g = $agreement->engagement;
        $c = $agreement->compensation;

        return [
            'person.legal_name' => $p->legal_name,
            'person.preferred_name' => $p->preferred_name ?? $p->legal_name,
            'person.email' => $p->email,
            'person.address' => $p->address,
            'person.tax_id' => $p->tax_id,
            'person.citizenship' => self::countryName($p->citizenship),
            'person.tax_residency' => self::countryName($p->tax_residency),
            'person.date_of_birth' => $p->date_of_birth,
            'person.id_document' => self::idDocument($p),
            'entity.name' => $e->name,
            'entity.legal_name' => $e->legal_name ?? $e->name,
            'entity.legal_form' => $e->legal_form,
            'entity.registration_number' => $e->registration_number,
            'entity.tax_id' => $e->tax_id,
            'entity.address' => $e->address,
            'entity.country' => self::countryName($e->country),
            // Default: the law of the country of incorporation.
            'entity.governing_law' => $e->governing_law ?? self::countryName($e->country),
            'entity.courts' => $e->dispute_courts,
            'engagement.title' => $g?->title,
            'engagement.department' => $g?->department,
            'engagement.start_date' => $g?->start_date->toDateString(),
            'engagement.end_date' => $g?->end_date?->toDateString(),
            'engagement.probation_end' => $g?->probation_end?->toDateString(),
            'engagement.type' => $g?->type->label(),
            'compensation.amount' => $c ? $this->formatAmount(BigDecimal::of($c->amount), $c->currency_code) : null,
            'compensation.currency' => $c?->currency_code,
            'compensation.period' => $c?->period->label(),
            'compensation.effective_from' => $c?->effective_from->toDateString(),
            'agreement.title' => $agreement->title,
            'agreement.effective_date' => $agreement->effective_date?->toDateString(),
            'agreement.expiry_date' => $agreement->expiry_date?->toDateString(),
            'today' => now()->toDateString(),
            ...collect($agreement->fields ?? [])
                ->filter(fn ($v) => filled($v))
                ->mapWithKeys(fn ($v, string $k) => [self::FILL_PREFIX.$k => (string) $v])
                ->all(),
        ];
    }

    /** "Cyprus" for CY: contracts name the country (English, like the text). */
    /**
     * "passport No. AB123456 issued in Ukraine, valid until 2031-05-01": the
     * verified (else newest) valid passport, else national ID card.
     */
    private static function idDocument(Person $person): ?string
    {
        $doc = $person->documents()->get()
            ->filter(fn (PersonDocument $d) => $d->type->provesIdentity() && ! $d->isExpired() && filled($d->number))
            ->sortBy(fn (PersonDocument $d) => [$d->type === PersonDocumentType::Passport ? 0 : 1, $d->verified_at === null ? 1 : 0])
            ->first();
        if ($doc === null) {
            return null;
        }

        $text = __($doc->type === PersonDocumentType::Passport ? 'passport No. :number' : 'ID card No. :number', ['number' => $doc->number], 'en');
        if ($doc->country !== null) {
            $text .= ' '.__('issued in :country', ['country' => self::countryName($doc->country)], 'en');
        }
        if ($doc->expires_on !== null) {
            $text .= ', '.__('valid until :date', ['date' => $doc->expires_on->toDateString()], 'en');
        }

        return $text;
    }

    private static function countryName(?string $code): ?string
    {
        if (blank($code)) {
            return null;
        }
        $name = \Locale::getDisplayRegion('-'.$code, 'en');

        return is_string($name) && $name !== '' && $name !== $code ? $name : $code;
    }

    /**
     * "4 500.00", "0.0125": thousands grouped by spaces, exact (no floats), at
     * the currency’s precision without trailing zeros (crypto may drop all
     * decimals; fiat and stablecoins keep 2).
     */
    public static function formatAmount(BigDecimal $amount, string $currency): string
    {
        $decimals = Currency::decimalsOf($currency);
        $minimum = Currency::query()->whereKey($currency)->value('kind') === 'crypto' ? 0 : min(2, $decimals);
        $exact = $amount->toScale($decimals, RoundingMode::HalfUp)->strippedOfTrailingZeros();
        $scaled = $exact->toScale(max($minimum, $exact->getScale()));

        [$int, $frac] = explode('.', (string) $scaled->abs()) + [1 => ''];
        $grouped = strrev(implode(' ', str_split(strrev($int), 3)));

        return ($scaled->isNegative() ? '-' : '').$grouped.($frac !== '' ? '.'.$frac : '');
    }
}
