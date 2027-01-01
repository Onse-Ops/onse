<?php

namespace App\Console\Commands;

use App\Counterparties\CounterpartyDocuments;
use App\Enums\AgreementStatus;
use App\Models\Agreement;
use App\Modules\Module;

/**
 * Files signed counterparty agreements that have no copy in the
 * counterparty's documents (a filing that failed, or a copy removed by
 * mistake). Safe to run any time: filing is idempotent.
 */
class FileCounterpartyAgreementsCommand extends ModuleCommand
{
    protected $signature = 'counterparties:file-agreements';

    protected $description = 'File signed counterparty agreements missing from the counterparty documents';

    public function module(): Module
    {
        return Module::Agreements;
    }

    public function handle(CounterpartyDocuments $documents): int
    {
        $filed = 0;
        Agreement::query()->whereNotNull('counterparty_id')->where('status', AgreementStatus::Signed->value)
            ->whereDoesntHave('filedCopies')
            ->each(function (Agreement $agreement) use ($documents, &$filed) {
                if ($documents->fileAgreement($agreement) !== null) {
                    $filed++;
                }
            });

        $this->line("{$filed} agreements filed.");

        return self::SUCCESS;
    }
}
