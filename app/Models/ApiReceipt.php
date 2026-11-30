<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One item an integration sent with an external_id: a resend with the same
 * id is reported as a duplicate instead of being booked again.
 *
 * @property int $id
 * @property int $integration_id
 * @property string $kind bank_line | transaction
 * @property string $external_id
 * @property string $subject_type bank_import_row | journal_entry
 * @property int|null $subject_id
 * @property CarbonImmutable|null $created_at
 */
class ApiReceipt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['integration_id', 'kind', 'external_id', 'subject_type', 'subject_id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
