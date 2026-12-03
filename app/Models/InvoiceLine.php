<?php

namespace App\Models;

use App\Enums\TaxKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property int $position
 * @property string $description
 * @property string $quantity
 * @property string $unit_price
 * @property int $gl_account_id
 * @property int|null $tax_rate_id
 * @property string|null $tax_name
 * @property TaxKind|null $tax_kind
 * @property string $tax_rate percent
 * @property string $net
 * @property string $tax
 */
class InvoiceLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['position', 'description', 'quantity', 'unit_price', 'gl_account_id', 'tax_rate_id', 'tax_name', 'tax_kind', 'tax_rate', 'net', 'tax'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:18',
            'unit_price' => 'decimal:18',
            'tax_rate' => 'decimal:4',
            'tax_kind' => TaxKind::class,
            'net' => 'decimal:18',
            'tax' => 'decimal:18',
        ];
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }
}
