<?php

namespace App\Enums;

enum JournalType: string
{
    case Expense = 'expense';
    case Income = 'income';
    case Transfer = 'transfer';
    case Intercompany = 'intercompany';
    case Manual = 'manual';
    case OpeningBalance = 'opening_balance';
    case Reversal = 'reversal';
    case PayrollAccrual = 'payroll_accrual';
    case PayrollPayment = 'payroll_payment';
    case Invoice = 'invoice';
    case Bill = 'bill';
    case InvoicePayment = 'invoice_payment';
    /** Recorded with a posting rule (App\Ledger\Rules). */
    case Rule = 'rule';
    /** What something is worth, or what is owed, was stated anew (RecordValue). No money moved. */
    case Value = 'value';

    public function label(): string
    {
        return match ($this) {
            self::Expense => __('Expense'),
            self::Income => __('Income'),
            self::Transfer => __('Transfer'),
            self::Intercompany => __('Intercompany transfer'),
            self::Manual => __('Manual journal'),
            self::OpeningBalance => __('Opening balance'),
            self::Reversal => __('Reversal'),
            self::PayrollAccrual => __('Payroll accrual'),
            self::PayrollPayment => __('Payroll payment'),
            self::Invoice => __('Sales invoice'),
            self::Bill => __('Purchase bill'),
            self::InvoicePayment => __('Invoice payment'),
            self::Rule => __('By posting rule'),
            self::Value => __('Value update'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
