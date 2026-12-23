<?php

use App\Http\ReadyController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', ReadyController::class);
Route::post('/projects', App\Http\ProjectController::class);
