<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\HashNut\HashNut;

// Signed by HashNut (checked in the handler), so no CSRF token.
Route::post('/extensions/gateways/hashnut/webhook', [HashNut::class, 'webhook'])->withoutMiddleware([PreventRequestForgery::class])->name('extensions.gateways.hashnut.webhook');
