<?php

/**
 * CI отправляет задание с уникальной меткой. За десять секунд в Redis должно появиться
 * имя отдельного worker. При sync, паузе worker или потере Redis ожидаем код выхода 1.
 * Внешний таймаут не считается успешной проверкой отказа.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Redis;

require __DIR__.'/../vendor/autoload.php';

$messages = require __DIR__.'/../resources/diagnostics.ru.php';
// docker compose exec не наследует переменные, установленные процессом запуска.
$_ENV['APP_KEY'] = file_get_contents('/run/luma/key');
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

if (config('queue.default') !== 'redis') {
    fwrite(STDERR, $messages['connection'].PHP_EOL);
    exit(1);
}

// Ограничения касаются только тестового отправителя. Учитываем время
// отправки и чтения, последняя операция Redis может занять ещё до секунды.
config([
    'database.redis.default.timeout' => 1,
    'database.redis.default.read_write_timeout' => 1,
]);
$deadline = hrtime(true) + 10_000_000_000;
$id = 'test:'.bin2hex(random_bytes(16));

try {
    dispatch(static function () use ($id) {
        Redis::setex($id, 60, gethostname());
    });

    while (hrtime(true) < $deadline) {
        $executor = Redis::get($id);
        if (hrtime(true) >= $deadline) {
            break;
        }
        if ($executor !== null) {
            if ($executor !== 'worker' || $executor === gethostname()) {
                fwrite(STDERR, $messages['executor'].PHP_EOL);
                exit(1);
            }
            exit(0);
        }
        usleep(200_000);
    }
} catch (Predis\PredisException) {
    fwrite(STDERR, $messages['redis'].PHP_EOL);
    exit(1);
}

fwrite(STDERR, $messages['deadline'].PHP_EOL);
exit(1);
