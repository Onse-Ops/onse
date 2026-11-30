<?php

use App\Ledger\ChartOfAccounts;
use App\Models\Entity;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the owner-funding accounts (2550 Loans from shareholders, 3150 Owner
 * contributions, 3300 Dividends and distributions) to existing entities.
 * Only these codes, and only where the code is still free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Entity::query()->each(fn (Entity $entity) => ChartOfAccounts::ensureFor($entity, ['2550', '3150', '3300']));
    }

    public function down(): void
    {
        // Accounts may already carry postings; leave them.
    }
};
