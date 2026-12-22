<?php

namespace App\Commitments;

use App\Models\BankImportRow;
use App\Models\ExpectedPayment;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Money that moved, whether a statement line or a wallet transfer. */
final readonly class PaymentLine
{
    public const BANK = 'bank';

    public const WALLET = 'wallet';

    /** @param  list<int>  $counterpartyIds  named by the entry it is booked in */
    private function __construct(
        public string $kind,
        public int $id,
        public int $moneyAccountId,
        public CarbonImmutable $date,
        /** Signed: in is positive. */
        public BigDecimal $amount,
        public string $currency,
        public string $text,
        /** Who it went to or came from, as the bank or chain names them. */
        public ?string $party,
        public array $counterpartyIds,
        /** The invoice it is booked as a payment of. */
        public ?int $invoiceId,
    ) {}

    public static function fromBank(BankImportRow $r): self
    {
        return new self(self::BANK, $r->id, $r->money_account_id, CarbonImmutable::parse($r->date), BigDecimal::of($r->amount), $r->moneyAccount->currency_code,
            trim("{$r->counterparty_name} {$r->description} {$r->reference}"), filled($r->counterparty_name) ? mb_strtolower(trim($r->counterparty_name)) : null, self::parties($r->journalEntry), self::invoice($r->journalEntry));
    }

    public static function fromWallet(WalletTransaction $t): self
    {
        $amount = BigDecimal::of($t->amount);

        return new self(self::WALLET, $t->id, $t->walletToken->money_account_id, CarbonImmutable::parse($t->occurred_at->setTimezone(config('app.timezone')))->startOfDay(),
            $t->direction === 'out' ? $amount->negated() : $amount, $t->currency_code, $t->counterpartyAddress(), mb_strtolower($t->counterpartyAddress()), self::parties($t->journalEntry), self::invoice($t->journalEntry));
    }

    public function key(): string
    {
        return "{$this->kind}:{$this->id}";
    }

    /** @return array{bank_import_row_id: int|null, wallet_transaction_id: int|null} */
    public function link(): array
    {
        return ['bank_import_row_id' => $this->kind === self::BANK ? $this->id : null, 'wallet_transaction_id' => $this->kind === self::WALLET ? $this->id : null];
    }

    public static function keyOf(ExpectedPayment $p): ?string
    {
        return match (true) {
            $p->bank_import_row_id !== null => self::BANK.":{$p->bank_import_row_id}",
            $p->wallet_transaction_id !== null => self::WALLET.":{$p->wallet_transaction_id}",
            default => null,
        };
    }

    private static function invoice(?JournalEntry $entry): ?int
    {
        return ($entry?->meta['source'] ?? null) === 'invoice' && isset($entry->meta['invoice_id']) ? (int) $entry->meta['invoice_id'] : null;
    }

    /** @return list<int> */
    private static function parties(?JournalEntry $entry): array
    {
        return $entry === null ? [] : array_values($entry->lines->map(fn (JournalLine $l) => $l->counterparty_id)->filter()->unique()->map(fn ($id) => (int) $id)->all());
    }
}
