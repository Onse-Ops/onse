<?php

namespace App\Jobs;

use App\Banking\BankRules;
use App\Models\BankImport;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Books the lines of an import that rules may book by themselves. Lines it doesn't reach stay in the inbox. */
class ApplyBankRulesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public int $importId, public int $userId, public int $after = 0) {}

    public function handle(BankRules $rules): void
    {
        $import = BankImport::query()->find($this->importId);
        $user = User::query()->find($this->userId);
        if ($import !== null && $user !== null) {
            $last = $rules->apply($import, $user, $this->after);
            if ($last !== null) {
                dispatch(new self($this->importId, $this->userId, $last));
            }
        }
    }
}
