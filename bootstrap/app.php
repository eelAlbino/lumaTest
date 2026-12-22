<?php

use Illuminate\Foundation\Application;

// Общий том и блокировка исключают гонку при первом старте двух процессов.
$key = fopen('/run/luma/key', 'c+');
if (!$key || !flock($key, LOCK_EX)) {
    throw new RuntimeException('APP_KEY');
}
if (filesize('/run/luma/key') === 0) {
    fwrite($key, 'base64:'.base64_encode(random_bytes(32)));
    fflush($key);
}
rewind($key);
$_ENV['APP_KEY'] = stream_get_contents($key);
fclose($key);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php')
    ->withMiddleware()
    ->withExceptions()
    ->create();
