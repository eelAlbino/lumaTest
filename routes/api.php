<?php

use App\Http\PositiveBigint;
use App\Http\ReadyController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', ReadyController::class);
Route::post('/projects', App\Http\ProjectController::class);
Route::get('/projects', [App\Http\ProjectController::class, 'index']);
Route::get('/projects/{project}', [App\Http\ProjectController::class, 'show']);

// До SQL и приведения к int исключаем переполнение и ведущие нули (ImportsTest::testRange).
$id = PositiveBigint::pattern();
Route::get('/projects/{project}/imports', [App\Http\HistoryController::class, 'imports'])->where('project', $id);
Route::get('/projects/{project}/runs', [App\Http\HistoryController::class, 'runs'])->where('project', $id);
Route::post('/projects/{project}/imports', [App\Http\ImportController::class, 'store'])->where('project', $id);
Route::get('/projects/{project}/imports/{import}', [App\Http\ImportController::class, 'show'])->where(['project' => $id, 'import' => $id]);
Route::post('/projects/{project}/runs', [App\Http\RunController::class, 'store'])->where('project', $id);
Route::get('/projects/{project}/runs/{run}', [App\Http\RunController::class, 'show'])->where(['project' => $id, 'run' => $id]);
Route::get('/projects/{project}/runs/{run}/report', [App\Http\RunController::class, 'report'])->where(['project' => $id, 'run' => $id]);
