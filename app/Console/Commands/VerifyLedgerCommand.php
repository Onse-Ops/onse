<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Nightly integrity check (PRD §12): every posted entry balances, has two or
 * more lines, and posts only to accounts of its own entity.
 */
class VerifyLedgerCommand extends Command
{
    protected $signature = 'ledger:verify';

    protected $description = 'Check that every posted journal entry is balanced and consistent';

    public function handle(): int
    {
        // Left join: a posted entry that lost all its lines must show up too.
        $unbalanced = DB::table('journal_entries as e')
            ->leftJoin('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->where('e.status', 'posted')
            ->groupBy('e.id', 'e.number')
            ->havingRaw('coalesce(sum(l.debit), 0) <> coalesce(sum(l.credit), 0) or count(l.id) < 2')
            ->pluck('e.number');

        $crossEntity = DB::table('journal_entries as e')
            ->join('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->where('e.status', 'posted')
            ->whereColumn('a.entity_id', '<>', 'e.entity_id')
            ->distinct()
            ->pluck('e.number');

        $problems = $unbalanced->merge($crossEntity)->unique()->values();

        if ($problems->isEmpty()) {
            $this->info('Ledger OK.');

            return self::SUCCESS;
        }

        Log::critical('Ledger integrity check failed', ['entries' => $problems->all()]);
        $this->error('Problems in: '.$problems->implode(', '));

        return self::FAILURE;
    }
}
