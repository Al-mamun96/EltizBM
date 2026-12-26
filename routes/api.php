<?php

use App\Http\Controllers\Api\AiSheetController;
use App\Http\Controllers\Api\BotAccountingController;
use App\Http\Controllers\Api\BotApiController;
use App\Http\Controllers\Api\FacebookInboxController;
use App\Http\Controllers\FacebookWebhookController;
use Illuminate\Support\Facades\Route;

// Credentials and scope are managed by each business in Settings > API & Automation.
Route::prefix('v1/bot')->middleware(['bot.token', 'throttle:bot-api'])->group(function () {
    Route::post('/facebook-events/claim', [FacebookInboxController::class, 'claim'])->middleware('bot.ability:automation:write');
    Route::post('/facebook-events/{id}/auto-reply', [FacebookInboxController::class, 'automatic'])->whereNumber('id')->middleware('bot.ability:facebook:send');
    Route::post('/facebook-events/{id}/draft', [FacebookInboxController::class, 'draft'])->whereNumber('id')->middleware('bot.ability:automation:write');
    Route::post('/facebook-events/{id}/order', [FacebookInboxController::class, 'order'])->whereNumber('id')->middleware(['bot.ability:orders:write', 'bot.idempotency']);
    Route::get('/health', [BotApiController::class, 'health']);
    Route::get('/products', [BotApiController::class, 'products'])->middleware('bot.ability:catalog:read');
    Route::get('/products/{id}', [BotApiController::class, 'product'])->whereNumber('id')->middleware('bot.ability:catalog:read');
    Route::get('/stock', [BotApiController::class, 'stock'])->middleware('bot.ability:catalog:read');
    Route::patch('/stock/batch', [BotApiController::class, 'updateStockBatch'])->middleware(['bot.ability:catalog:write', 'bot.idempotency']);
    Route::delete('/products/{id}', [BotApiController::class, 'destroyProduct'])->whereNumber('id')->middleware(['bot.ability:catalog:write', 'bot.idempotency']);
    Route::get('/reports/summary', [BotApiController::class, 'reportsSummary'])->middleware('bot.ability:reports:read');
    Route::get('/orders/{orderNumber}', [BotApiController::class, 'orderStatus'])->middleware('bot.ability:orders:read');
    Route::post('/orders', [BotApiController::class, 'storeOrder'])->middleware(['bot.ability:orders:write', 'bot.idempotency']);
    Route::patch('/orders/{orderNumber}', [BotApiController::class, 'updateOrder'])->middleware(['bot.ability:orders:write', 'bot.idempotency']);
    Route::get('/account-categories', [BotAccountingController::class, 'categories'])->middleware('bot.ability:transactions:write');
    Route::post('/transactions', [BotAccountingController::class, 'store'])->middleware(['bot.ability:transactions:write', 'bot.idempotency']);
    Route::get('/employees', [BotAccountingController::class, 'employees'])->middleware('bot.ability:transactions:write');
    Route::get('/employees/{id}/payments', [BotAccountingController::class, 'employeePayments'])->whereNumber('id')->middleware('bot.ability:transactions:write');
    Route::post('/employees/{id}/payments', [BotAccountingController::class, 'storeEmployeePayment'])->whereNumber('id')->middleware(['bot.ability:transactions:write', 'bot.idempotency']);
    Route::get('/automation/config', [BotAccountingController::class, 'configuration'])->middleware('bot.ability:automation:read');
    Route::get('/ai-sheet', [AiSheetController::class, 'sheet'])->middleware('bot.ability:automation:write');
    Route::post('/ai-conversations/context', [AiSheetController::class, 'context'])->middleware('bot.ability:automation:write');
    Route::post('/ai-conversations/{id}/correction', [AiSheetController::class, 'correction'])->whereNumber('id')->middleware('bot.ability:automation:write');
});

Route::get('/webhooks/facebook', [FacebookWebhookController::class, 'verify']);
Route::post('/webhooks/facebook', [FacebookWebhookController::class, 'receive']);
