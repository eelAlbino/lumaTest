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

// В тестах даже включение флага после загрузки не открывает сеть.
$app->booted(function () {
    Illuminate\Support\Facades\Http::preventStrayRequests();
    if (config('runs.enabled') && config('runs.mode')==='live' && getenv('DB_DATABASE')!=='luma_test') {
        Illuminate\Support\Facades\Http::allowStrayRequests([
            'https://api.openai.com/v1/responses',
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent',
        ]);
    }
});

return $app;
