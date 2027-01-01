<?php

namespace App\Actions;

use App\Audit\Audit;
use App\Compliance\DirectorAccess;
use App\Enums\Permission;
use App\Models\Counterparty;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\User;
use App\People\PeopleAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Archive or restore a counterparty, money account or person (web archive
 * buttons, assistant). $archived = null toggles. Archived records drop out
 * of pickers; nothing is deleted.
 */
final class SetArchived
{
    /** Counterparties are holding-wide: finance.post in any entity. */
    public function counterparty(User $user, Counterparty $counterparty, ?bool $archived = null): Counterparty
    {
        if (! $user->access()->canAnywhere(Permission::FinancePost)) {
            throw new AuthorizationException;
        }

        return $this->apply($counterparty, $archived);
    }

    public function moneyAccount(User $user, MoneyAccount $account, ?bool $archived = null): MoneyAccount
    {
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $account->entity_id);

        return $this->apply($account, $archived);
    }

    public function person(User $user, Person $person, ?bool $archived = null): Person
    {
        if (! PeopleAccess::can($user, $person, Permission::PeopleManage)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $person, $archived) {
            if ($person->archived_at !== null && $archived !== true) {
                DirectorAccess::checkRestore($user, $person);
            }

            return $this->apply($person, $archived);
        });
    }

    /**
     * @template T of Counterparty|MoneyAccount|Person
     *
     * @param  T  $model
     * @return T
     */
    private function apply(Counterparty|MoneyAccount|Person $model, ?bool $archived): Counterparty|MoneyAccount|Person
    {
        $archived ??= $model->archived_at === null;
        // Already in that state: keep the original archive date.
        if ($archived !== ($model->archived_at !== null)) {
            $model->forceFill(['archived_at' => $archived ? now() : null])->save();
            Audit::log($archived ? 'archived' : 'restored', $model);
        }

        return $model;
    }
}
