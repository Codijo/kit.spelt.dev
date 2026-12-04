<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando os dados de uso da conta foram eliminados (AccountPurgeService). A conta em si fica: é o
 * vínculo com o Spelt, e quem volta com um plano novo reativa a mesma conta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_accounts', function (Blueprint $table) {
            $table->timestamp('purged_at')->nullable()->after('provisioning_status');
        });
    }

    public function down(): void
    {
        Schema::table('core_accounts', function (Blueprint $table) {
            $table->dropColumn('purged_at');
        });
    }
};
