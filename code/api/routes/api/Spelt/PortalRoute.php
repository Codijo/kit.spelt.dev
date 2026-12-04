<?php

use App\Http\Controllers\Spelt\PortalController;
use Illuminate\Support\Facades\Route;

// SSO reverso — link "Gerenciar assinatura" (produto → portal Customer do Spelt). §8.5.
// Só o Admin: é o caminho para mudar o plano e a forma de pagamento.
Route::middleware(['auth:api', 'account.admin'])->post('/spelt/portal-link', PortalController::class);
