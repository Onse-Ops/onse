<?php

namespace App\Models;

use App\Enums\MoneyAccountType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Where money sits (bank, cash, wallet, a person's pocket). Backed 1:1 by a
 * currency-restricted GL account; its balance is that account's balance.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $gl_account_id
 * @property string $name
 * @property MoneyAccountType $type
 * @property string $currency_code
 * @property string|null $institution
 * @property string|null $identifier
 * @property int|null $person_id
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property bool $pays_payroll chosen to pay people (bank and provider accounts)
 * @property bool $payroll_default suggested first for payroll in its currency
 */
class MoneyAccount extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'gl_account_id', 'name', 'type', 'currency_code', 'institution', 'identifier', 'person_id', 'notes', 'pays_payroll', 'payroll_default'];

    protected function casts(): array
    {
        return ['type' => MoneyAccountType::class, 'archived_at' => 'datetime', 'pays_payroll' => 'boolean', 'payroll_default' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /**
     * Nothing refers to it yet: no journal line (drafts included), bank
     * import, commitment, wallet token or payroll payment/refund.
     * Only then may its currency still be corrected.
     */
    public function isUnused(): bool
    {
        if (JournalLine::query()->where('gl_account_id', $this->gl_account_id)->exists()) {
            return false;
        }
        foreach (['bank_imports', 'bank_import_rows', 'commitments', 'wallet_tokens', 'payroll_payments', 'payroll_refunds'] as $table) {
            if (DB::table($table)->where('money_account_id', $this->id)->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rename the account and, while it still carries the same name (or that
     * name with the currency), its GL account: journals and the chart show the GL name. A name given to the
     * GL account in the chart on purpose is left alone.
     */
    public function rename(string $name): void
    {
        $old = $this->name;
        if ($name === $old) {
            return;
        }
        $this->update(['name' => $name]);

        // Bank and cash accounts name theirs "{name} (EUR)".
        $suffix = ' ('.$this->currency_code.')';
        $gl = $this->glAccount()->first();
        if ($gl !== null && in_array($gl->name, [$old, $old.$suffix], true)) {
            $gl->update(['name' => $gl->name === $old ? $name : $name.$suffix]);
        }
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @param Builder<MoneyAccount> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }
}
