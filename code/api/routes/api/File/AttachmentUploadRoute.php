<?php

use App\Http\Controllers\File\AttachmentUploadLinkController;
use Illuminate\Support\Facades\Route;

// Sem credencial: quem autoriza é o token, de um envio e 10 minutos. O teto por IP segura quem tenta adivinhar.
Route::put('/file/uploads/{token}', [AttachmentUploadLinkController::class, 'update'])
    ->middleware('throttle:60,1')
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('file.upload-link');
