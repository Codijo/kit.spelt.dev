<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Os arquivos que o cliente envia.
 *
 * Uma tabela só para todo arquivo de todo produto: quem diz ONDE o produto aceita arquivo é o
 * `AttachmentCatalog`, e cada linha aponta para o seu dono (um Negócio, um Lead, a própria conta).
 *
 * ── Por que o dono não tem FK ─────────────────────────────────────────────
 *
 * `attachable_type`/`attachable_id` são texto: o dono pode ter ULID ou id inteiro, e a tabela dele ainda nem existe
 * quando esta migration roda. Quem apaga o dono chama `AttachmentService::deleteFor()`; o que escapar, o
 * `attachment:purge` recolhe (linha cujo dono não existe mais).
 *
 * ── Por que `path` é único ────────────────────────────────────────────────
 *
 * A chave do objeto leva o id da linha, nunca o nome do arquivo. Duas linhas com a mesma chave seriam dois donos
 * para um objeto só: apagar uma apagaria o arquivo da outra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('account_id')->constrained('core_accounts')->cascadeOnDelete();
            // Quem enviou. Fica nulo se o usuário for removido: o arquivo é da conta, não dele.
            $table->foreignUlid('user_id')->nullable()->constrained('core_account_users')->nullOnDelete();

            // Chave do AttachmentCatalog (`deal`, `avatar`) e o dono do arquivo.
            $table->string('type', 40);
            $table->string('attachable_type', 120);
            $table->string('attachable_id', 36);

            // O nome que o cliente deu, só para exibir e para o download. Não entra na chave do objeto.
            $table->string('name');
            $table->string('path', 500)->unique('file_attachments_path_uk');
            $table->unsignedBigInteger('size');
            $table->string('mime_type', 120)->nullable();
            // SHA-256 do conteúdo enviado.
            $table->string('checksum', 64)->nullable();

            // Público = imagem aberta pela URL do bucket (prefixo `public/`). O resto só sai pela API.
            $table->boolean('is_public')->default(false);
            $table->string('url', 1000)->nullable();

            $table->timestamps();

            // A listagem: os arquivos de um dono, dentro da conta.
            $table->index(['account_id', 'attachable_type', 'attachable_id'], 'file_attachments_owner_ix');
            // A limpeza varre por uso, sem olhar a conta.
            $table->index(['type', 'attachable_id'], 'file_attachments_type_owner_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_attachments');
    }
};
