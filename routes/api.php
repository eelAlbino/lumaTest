<?php

use App\Http\ReadyController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', ReadyController::class);
