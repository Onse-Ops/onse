<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Crypto amounts arrive from chains with up to 18 decimals (BSC USDT,
     * ETH…). Validate stored amounts at full precision; display still
     * rounds to a readable number of places.
     */
    public function up(): void
    {
        DB::table('currencies')->whereIn('kind', ['crypto', 'stablecoin'])->update(['decimals' => 18]);
    }

    public function down(): void
    {
        // Precision is not narrowed back: existing amounts may need it.
    }
};
