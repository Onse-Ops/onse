<?php

use App\People\PayoutSeal;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Seal payout details (see PayoutSeal) and keep, on each payroll line, the
     * details approved with the run. Existing details are sealed as they are.
     */
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->string('payout_seal', 64)->nullable();
            $table->string('payout_pending_seal', 64)->nullable();
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->text('payout_snapshot')->nullable();
        });

        DB::table('persons')->where(fn ($q) => $q->whereNotNull('payout_details')->orWhereNotNull('payout_pending'))
            ->orderBy('id')->select(['id', 'payout_details', 'payout_pending'])
            ->each(function (object $row) {
                DB::table('persons')->where('id', $row->id)->update([
                    'payout_seal' => PayoutSeal::sign($row->id, $this->decrypt($row->payout_details)),
                    'payout_pending_seal' => PayoutSeal::sign($row->id, $this->decrypt($row->payout_pending)),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('payroll_lines', fn (Blueprint $table) => $table->dropColumn('payout_snapshot'));
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn(['payout_seal', 'payout_pending_seal']));
    }

    /** @return array<string, mixed>|null */
    private function decrypt(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        try {
            $decoded = json_decode(Crypt::decryptString($value), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
};
