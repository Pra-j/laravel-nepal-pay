<?php

use Illuminate\Support\Facades\Route;
use NepalPay\Http\Controllers\CallbackController;

Route::get('{gateway}/{payment}/{outcome}', CallbackController::class)
    ->whereIn('gateway', ['esewa', 'khalti'])
    ->whereUuid('payment')
    ->whereIn('outcome', ['return', 'cancel'])
    ->name('callback');
