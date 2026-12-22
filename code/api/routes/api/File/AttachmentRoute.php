<?php

use App\Http\Controllers\File\AttachmentController;
use Illuminate\Support\Facades\Route;

$ulid = '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}';

Route::middleware(['auth:api', 'spelt.access'])
    ->prefix('file')
    ->group(function () use ($ulid) {
        // `type` (uso do AttachmentCatalog) e `id` (o dono) vão na query do GET e no corpo do POST.
        Route::get('/attachments', [AttachmentController::class, 'index']);
        Route::post('/attachments', [AttachmentController::class, 'store']);

        // Sem `update`: trocar o arquivo é enviar outro. O privado só sai por aqui, com a conta conferida.
        Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download'])->where('attachment', $ulid);
        Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->where('attachment', $ulid);
    });
