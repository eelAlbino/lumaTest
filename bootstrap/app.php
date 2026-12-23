<?php

use Illuminate\Foundation\Application;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php')
    ->withMiddleware()
    ->withExceptions(function (Illuminate\Foundation\Configuration\Exceptions $exceptions) {
        $exceptions->render(function (Illuminate\Http\Exceptions\PostTooLargeException $e) {
            return response()->json(['code'=>'large', 'message'=>(require resource_path('imports.ru.php'))['large']], 413);
        });
    })
    ->create();

// Даже при ошибке допуска клиент без явной подмены не выходит в сеть.
$app->booted(fn()=>Illuminate\Support\Facades\Http::preventStrayRequests());

return $app;
