<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_account_users', function (Blueprint $table) {
            // Espelho do papel do membro no Spelt (UserRole). Nulo = opera, nunca administra a conta.
            $table->string('role', 20)->nullable()->after('status');
        });

        // Até aqui o SSO criava um usuário só por conta, com o e-mail dela, e ele fazia tudo. Fica Admin até o
        // primeiro SSO com a pessoa (que o adota pelo e-mail) ou o spelt:members:reconcile (que o desativa).
        DB::table('core_account_users')->update(['role' => 'admin']);
    }

    public function down(): void
    {
        Schema::table('core_account_users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
