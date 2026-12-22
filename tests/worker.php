<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Redis;

require __DIR__.'/../vendor/autoload.php';

(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

// Уникальная метка живёт минуту. Подписанное задание проверяет и общий ключ.
$id = 'test:'.bin2hex(random_bytes(16));
dispatch(static function () use ($id) {
    Redis::setex($id, 60, 'done');
});

for ($i = 0; $i < 50; $i++) {
    usleep(200_000);
    if (Redis::get($id) === 'done') {
        exit(0);
    }
}
exit(1);
