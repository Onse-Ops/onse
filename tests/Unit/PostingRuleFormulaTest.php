<?php

namespace Tests\Unit;

use App\Ledger\LedgerException;
use App\Ledger\Rules\Formula;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PostingRuleFormulaTest extends TestCase
{
    /** @return list<array{string, string}> */
    public static function sums(): array
    {
        return [
            ['a - b', '7'], ['a - b - b', '4'], ['a + b * 2', '16'], ['(a + b) * 2', '26'], ['a / 4 / 5', '0.5'],
            ['-b + a', '7'], ['a * -b', '-30'], ['комісія × 0.1', '0.2'], ['0.1 + 0.2', '0.3'], ['a - -b', '13'], ['a*b/b', '10'],
        ];
    }

    #[DataProvider('sums')]
    public function test_it_calculates_exactly(string $formula, string $expected): void
    {
        $values = ['a' => BigDecimal::of(10), 'b' => BigDecimal::of(3), 'комісія' => BigDecimal::of(2)];
        $this->assertTrue(Formula::parse($formula)->evaluate($values)->isEqualTo($expected), $formula);
    }

    /** @return list<array{string}> */
    public static function nonsense(): array
    {
        return [[''], [' '], ['a -'], ['* a'], ['(a'], ['a)'], ['a b'], ['2 a'], ['1,5'], ['1.2.3'], ['a ** b'], ['a; b'], ['$a'], ['max(a)'], [str_repeat('a+', 150).'a']];
    }

    #[DataProvider('nonsense')]
    public function test_it_refuses_anything_else(string $formula): void
    {
        $this->expectException(LedgerException::class);
        Formula::parse($formula);
    }

    public function test_it_names_its_fields(): void
    {
        $this->assertSame(['sold', 'fee'], Formula::parse('sold - fee * 2 + sold')->names());
    }

    public function test_dividing_by_zero_is_reported(): void
    {
        $this->expectExceptionMessage('divides by zero');
        Formula::parse('1 / a')->evaluate(['a' => BigDecimal::zero()]);
    }
}
