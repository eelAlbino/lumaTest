<?php

use App\Http\ReadyController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', ReadyController::class);
Route::post('/projects', App\Http\ProjectController::class);

// Генерируем альтернативы по первой цифре, отличающейся от максимума bigint.
$max = (string) PHP_INT_MAX;
$patterns = ['[1-9][0-9]{0,17}', $max];
foreach (str_split($max) as $index => $digit) {
    $min = $index === 0 ? 1 : 0;
    if ($digit > $min) {
        $patterns[] = substr($max, 0, $index)."[$min-".($digit - 1).'][0-9]{'.(18 - $index).'}';
    }
}
$id = '(?:'.implode('|', $patterns).')';
Route::post('/projects/{project}/imports', [App\Http\ImportController::class, 'store'])->where('project', $id);
Route::get('/projects/{project}/imports/{import}', [App\Http\ImportController::class, 'show'])->where(['project'=>$id, 'import'=>$id]);
Route::post('/projects/{project}/runs', [App\Http\RunController::class, 'store'])->where('project', $id);
Route::get('/projects/{project}/runs/{run}', [App\Http\RunController::class, 'show'])->where(['project'=>$id, 'run'=>$id]);
Route::get('/projects/{project}/runs/{run}/report', [App\Http\RunController::class, 'report'])->where(['project'=>$id, 'run'=>$id]);
