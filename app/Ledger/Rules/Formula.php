<?php

namespace App\Ledger\Rules;

use App\Ledger\LedgerException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The arithmetic of a posting rule: numbers, field names, + − × ÷ and
 * parentheses ("sold - fee", "1 / market_rate"). Exact decimals, no
 * functions, nothing is ever evaluated as code.
 */
final class Formula
{
    public const MAX_LENGTH = 200;

    /** Digits kept by a division; results are rounded to the currency later. */
    private const DIVISION_SCALE = 30;

    /** A name used in formulas: letters of any alphabet, digits, underscore. */
    public const NAME = '\p{L}[\p{L}\p{N}_]{0,39}';

    private int $at = 0;

    /** @var array<string, BigDecimal> */
    private array $values = [];

    /** @param list<string> $tokens */
    private function __construct(private readonly array $tokens, private readonly string $field) {}

    public static function parse(string $text, string $field = 'formula'): self
    {
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new LedgerException(__('The formula is too long.'), $field);
        }
        $text = strtr($text, ['−' => '-', '×' => '*', '÷' => '/']);
        preg_match_all('/\G\s*('.self::NAME.'|\d+(?:\.\d+)?|[-+*\/()])/u', $text, $m);
        if (trim($text) === '' || trim(mb_substr($text, mb_strlen(implode('', $m[0])))) !== '') {
            throw new LedgerException(__('Check the formula: use field names, numbers and + - * / ( ).'), $field);
        }
        $formula = new self($m[1], $field);
        // A dry run finds a formula that doesn't add up ("sold - ").
        $formula->values = array_fill_keys($formula->names(), BigDecimal::one());
        $formula->run(check: true);

        return $formula;
    }

    /** @return list<string> the fields it uses */
    public function names(): array
    {
        return array_values(array_unique(array_filter($this->tokens, fn (string $t) => preg_match('/^\p{L}/u', $t) === 1)));
    }

    /** The field it consists of, when it is nothing else. */
    public function single(): ?string
    {
        return count($this->tokens) === 1 ? ($this->names()[0] ?? null) : null;
    }

    /** @param array<string, BigDecimal> $values by field name */
    public function evaluate(array $values): BigDecimal
    {
        $this->values = $values;

        return $this->run();
    }

    private function run(bool $check = false): BigDecimal
    {
        $this->at = 0;
        $result = $this->sum($check);
        if ($this->at < count($this->tokens)) {
            $this->fail();
        }

        return $result;
    }

    private function sum(bool $check): BigDecimal
    {
        $left = $this->product($check);
        while (in_array($op = $this->peek(), ['+', '-'], true)) {
            $this->at++;
            $right = $this->product($check);
            $left = $op === '+' ? $left->plus($right) : $left->minus($right);
        }

        return $left;
    }

    private function product(bool $check): BigDecimal
    {
        $left = $this->factor($check);
        while (in_array($op = $this->peek(), ['*', '/'], true)) {
            $this->at++;
            $right = $this->factor($check);
            if ($op === '*') {
                $left = $left->multipliedBy($right);
            } elseif (! $right->isZero()) {
                $left = $left->dividedBy($right, self::DIVISION_SCALE, RoundingMode::HalfUp);
            } elseif (! $check) {
                throw new LedgerException(__('The formula divides by zero.'), $this->field);
            }
        }

        return $left;
    }

    private function factor(bool $check): BigDecimal
    {
        $token = $this->peek();
        $this->at++;
        if ($token === '-') {
            return $this->factor($check)->negated();
        }
        if ($token === '(') {
            $inner = $this->sum($check);
            if ($this->peek() !== ')') {
                $this->fail();
            }
            $this->at++;

            return $inner;
        }
        if ($token === null || in_array($token, ['+', '*', '/', ')'], true)) {
            $this->fail();
        }
        if (preg_match('/^\d/', $token) === 1) {
            return BigDecimal::of($token);
        }

        return $this->values[$token] ?? throw new LedgerException(__('The formula uses “:name”, which is not a field with a number.', ['name' => $token]), $this->field);
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->at] ?? null;
    }

    private function fail(): never
    {
        throw new LedgerException(__('Check the formula: use field names, numbers and + - * / ( ).'), $this->field);
    }
}
