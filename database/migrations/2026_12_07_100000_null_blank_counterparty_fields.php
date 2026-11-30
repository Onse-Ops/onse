<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The assistant import stored empty cells as '' (char(2) country padded to
 * "  "): make them NULL, as the web form does.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['country', 'email', 'website', 'login', 'tax_id', 'notes'] as $column) {
            DB::table('counterparties')->whereNotNull($column)->whereRaw("trim({$column}) = ''")->update([$column => null]);
        }
    }

    public function down(): void {}
};
