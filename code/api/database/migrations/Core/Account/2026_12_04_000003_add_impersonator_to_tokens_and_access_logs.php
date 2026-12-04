<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sessão de suporte do Spelt ("Entrar como cliente"): a pessoa do Seller entra com o papel do membro representado.
 * O token guarda quem ela é, e o registro de acesso a grava, para o Marco Civil apontar quem de fato usou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('impersonator_spelt_user_id', 26)->nullable()->after('user_agent');
            $table->string('impersonator_name')->nullable()->after('impersonator_spelt_user_id');
            $table->string('impersonator_email')->nullable()->after('impersonator_name');
        });

        Schema::table('core_account_access_logs', function (Blueprint $table) {
            $table->string('impersonator_spelt_user_id', 26)->nullable()->after('email');
            // '' = o próprio membro. NOT NULL para a chave única separar a sessão de suporte do uso do membro.
            $table->string('impersonator_email')->default('')->after('impersonator_spelt_user_id');

            $table->dropUnique('core_account_access_logs_key');
            $table->unique(['user_id', 'ip', 'port', 'date', 'impersonator_email'], 'core_account_access_logs_key');
        });
    }

    public function down(): void
    {
        Schema::table('core_account_access_logs', function (Blueprint $table) {
            $table->dropUnique('core_account_access_logs_key');
            $table->unique(['user_id', 'ip', 'port', 'date'], 'core_account_access_logs_key');
            $table->dropColumn(['impersonator_spelt_user_id', 'impersonator_email']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['impersonator_spelt_user_id', 'impersonator_name', 'impersonator_email']);
        });
    }
};
