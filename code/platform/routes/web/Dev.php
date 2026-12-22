<?php

use App\Http\Controllers\Dev\AttachmentsDemoController;
use Illuminate\Support\Facades\Route;

/**
 * Telas de exemplo — só em desenvolvimento (o controller responde 404 fora de `local`).
 *
 * Ficam atrás do guard porque usam a sessão: o cartão fala com a API do produto com o token
 * de quem está logado.
 */
Route::middleware('auth.token')->group(function () {
    Route::get('/dev/attachments', AttachmentsDemoController::class)->name('dev.attachments');
});
