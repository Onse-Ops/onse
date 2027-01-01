<?php

namespace App\Invoicing;

use App\Enums\InvoiceKind;
use App\Ledger\Money;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\MoneyAccount;
use App\Models\TaxRate;
use App\Models\Wallet;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\AgreementRenderer;
use App\Support\Pdf\SafePdf;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * What an invoice shows (the page preview and the PDF read the same data):
 * parties, lines, tax by rate, totals, tax notes and how to pay. Documents go
 * out in English, like the books.
 */
final class InvoiceDocument
{
    /** @return array<string, mixed> */
    public static function data(Invoice $invoice): array
    {
        $invoice->loadMissing(['entity', 'counterparty', 'partnerEntity', 'lines', 'creditOf']);
        $c = $invoice->currency_code;
        $fmt = fn ($v) => AgreementRenderer::formatAmount(Money::of((string) $v), $c);
        $parties = $invoice->parties ?? self::draftParties($invoice);

        // Tax by rate, and each rate's note once (reverse charge wording…).
        $taxes = [];
        $notes = [];
        foreach ($invoice->lines as $line) {
            $key = $line->tax_name ?? '';
            if ($key !== '' && $line->tax_kind?->charges()) {
                $taxes[$key] = ($taxes[$key] ?? BigDecimal::zero())->plus(Money::of($line->tax));
            }
        }
        if ($invoice->lines->pluck('tax_rate_id')->filter()->isNotEmpty()) {
            $notes = TaxRate::query()->whereIn('id', $invoice->lines->pluck('tax_rate_id')->filter()->unique())
                ->whereNotNull('note')->pluck('note')->unique()->values()->all();
        }

        $options = $invoice->payment_options ?? [];
        $accounts = MoneyAccount::query()->whereIn('id', $options['accounts'] ?? [])->orderBy('currency_code')->get()
            ->map(fn (MoneyAccount $m) => ['name' => $m->name, 'institution' => $m->institution, 'identifier' => $m->identifier, 'currency' => $m->currency_code])->all();
        // A draft shows what it will be issued with; an issued document stays as it was sent.
        $wallets = Wallet::query()->with('tokens')->whereIn('id', $invoice->isDraft() && ! Modules::on(Module::Crypto) ? [] : $options['wallets'] ?? [])->orderBy('chain')->get()
            ->map(fn (Wallet $w) => [
                'network' => (string) config("crypto.chains.{$w->chain}.name", $w->chain),
                'address' => $w->address,
                'tokens' => $w->tokens->reject(fn ($t) => $t->isNative())->pluck('currency_code')->unique()->sort()->values()->all(),
            ])->all();

        $sales = $invoice->kind === InvoiceKind::Sales;

        return [
            'title' => $invoice->isCreditNote() ? 'Credit note' : ($sales ? 'Invoice' : 'Bill'),
            'number' => $invoice->number,
            'draft' => $invoice->isDraft(),
            'reference' => $invoice->reference,
            'creditOf' => $invoice->creditOf?->number,
            'issueDate' => $invoice->issue_date->toDateString(),
            'dueDate' => $invoice->due_date?->toDateString(),
            'supplyDate' => $invoice->supply_date?->toDateString(),
            'currency' => $c,
            'seller' => $parties['seller'],
            'buyer' => $parties['buyer'],
            'lines' => $invoice->lines->map(fn (InvoiceLine $l) => [
                'description' => $l->description,
                'quantity' => Money::str(Money::of($l->quantity)),
                'unitPrice' => $fmt($l->unit_price),
                'tax' => $l->tax_name,
                'net' => $fmt($l->net),
            ])->all(),
            'subtotal' => $fmt($invoice->subtotal),
            'taxes' => collect($taxes)->map(fn (BigDecimal $v, string $name) => ['name' => $name, 'amount' => $fmt($v)])->values()->all(),
            'total' => $fmt($invoice->total),
            'paid' => Money::of($invoice->paid_total)->isPositive() ? $fmt($invoice->paid_total) : null,
            'due' => $fmt($invoice->due()),
            'taxNotes' => $notes,
            'notes' => $invoice->notes,
            'accounts' => $accounts,
            'wallets' => $wallets,
            'footer' => $sales ? $invoice->entity->invoice_footer : null,
        ];
    }

    public static function pdf(Invoice $invoice): string
    {
        $data = self::data($invoice);
        $data['logo'] = $invoice->kind === InvoiceKind::Sales ? self::logo($invoice) : null;

        return SafePdf::view('invoices.document', ['doc' => $data])->output();
    }

    public static function fileName(Invoice $invoice): string
    {
        $what = $invoice->isCreditNote() ? 'credit-note' : ($invoice->kind === InvoiceKind::Sales ? 'invoice' : 'bill');

        return $what.'-'.Str::slug($invoice->number ?? 'draft-'.$invoice->id).'.pdf';
    }

    /** The company logo as a data URI (the PDF renderer loads nothing from outside). */
    private static function logo(Invoice $invoice): ?string
    {
        $path = $invoice->entity->logo_path;
        $disk = Storage::disk(config('filesystems.documents'));
        if ($path === null || ! $disk->exists($path)) {
            return null;
        }
        $mime = $disk->mimeType($path);
        if (! is_string($mime) || ! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            return null; // the PDF renderer does not draw SVG or WebP reliably
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) $disk->get($path));
    }

    /**
     * Before issue the parties are read live (the snapshot is taken on issue).
     *
     * @return array{seller: array<string, string|null>, buyer: array<string, string|null>}
     */
    private static function draftParties(Invoice $invoice): array
    {
        $company = fn ($e) => $e === null ? [] : [
            'name' => $e->legal_name ?? $e->name, 'address' => $e->address, 'country' => $e->country,
            'registration_number' => $e->registration_number, 'tax_id' => $e->tax_id, 'vat_id' => $e->vat_id, 'email' => $e->email,
        ];
        $other = $invoice->partnerEntity !== null ? $company($invoice->partnerEntity) : [
            'name' => $invoice->counterparty?->name, 'address' => $invoice->counterparty?->address, 'country' => $invoice->counterparty?->country,
            'registration_number' => null, 'tax_id' => $invoice->counterparty?->tax_id, 'vat_id' => null, 'email' => $invoice->counterparty?->email,
        ];
        $us = $company($invoice->entity);

        return $invoice->kind === InvoiceKind::Sales ? ['seller' => $us, 'buyer' => $other] : ['seller' => $other, 'buyer' => $us];
    }
}
