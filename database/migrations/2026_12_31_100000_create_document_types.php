<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Columns that store a type key. */
    private const USERS = ['agreements', 'agreement_templates', 'counterparty_documents', 'entity_documents'];

    /**
     * Document types become a list owners edit (Settings → Document types)
     * instead of three enums. Documents keep storing the type's `key`, which
     * never changes, so existing rows, the MCP tools and the API still work.
     * Built-in types keep `name` null and show their translated default.
     */
    public function up(): void
    {
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name', 80)->nullable();
            // Where the type is offered: agreements with people; counterparty
            // agreements and files; company files.
            $table->boolean('for_people')->default(false);
            $table->boolean('for_counterparties')->default(false);
            $table->boolean('for_companies')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        $now = now();
        $rows = [];
        foreach ([
            // The former AgreementType, CounterpartyDocumentType and EntityDocumentType.
            'employment_contract' => ['people'],
            'service_agreement' => ['people', 'counterparties'],
            'amendment' => ['people', 'counterparties'],
            'nda' => ['people', 'counterparties'],
            'ip_assignment' => ['people'],
            'policy' => ['people'],
            'equity_grant' => ['people'],
            'termination' => ['people'],
            'contract' => ['counterparties'],
            'order' => ['counterparties'],
            'certificate' => ['counterparties'],
            'kyc' => ['counterparties'],
            'incorporation' => ['companies'],
            'articles' => ['companies'],
            'register_extract' => ['companies'],
            'shareholders' => ['companies'],
            'resolution' => ['companies'],
            'licence' => ['companies'],
            'tax' => ['companies'],
            'bank' => ['companies'],
            'other' => ['counterparties', 'companies'],
        ] as $key => $areas) {
            $rows[$key] = [
                'key' => $key,
                'name' => null,
                'for_people' => in_array('people', $areas, true),
                'for_counterparties' => in_array('counterparties', $areas, true),
                'for_companies' => in_array('companies', $areas, true),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        // Any value the enums never had keeps working, named after itself.
        foreach (self::USERS as $table) {
            foreach (DB::table($table)->distinct()->pluck('type') as $key) {
                $rows[$key] ??= ['key' => $key, 'name' => $key, 'for_people' => false, 'for_counterparties' => false, 'for_companies' => false, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DB::table('document_types')->insert(array_values($rows));

        // A used type can't disappear (Postgres; SQLite relies on DocumentTypes::usage).
        if (DB::getDriverName() === 'pgsql') {
            foreach (self::USERS as $table) {
                Schema::table($table, fn (Blueprint $t) => $t->foreign('type')->references('key')->on('document_types')->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (self::USERS as $table) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign(['type']));
            }
        }
        Schema::dropIfExists('document_types');
    }
};
