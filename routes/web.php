<?php

declare(strict_types=1);

use Countersign\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ReviewController::class, 'index'])->name('index');
Route::get('/history', [ReviewController::class, 'history'])->name('history');
Route::get('/{approvalRequest}', [ReviewController::class, 'show'])->whereUuid('approvalRequest')->name('show');
Route::post('/{approvalRequest}/approve', [ReviewController::class, 'approve'])->whereUuid('approvalRequest')->name('approve');
Route::post('/{approvalRequest}/reject', [ReviewController::class, 'reject'])->whereUuid('approvalRequest')->name('reject');
Route::post('/{approvalRequest}/withdraw', [ReviewController::class, 'withdraw'])->whereUuid('approvalRequest')->name('withdraw');
