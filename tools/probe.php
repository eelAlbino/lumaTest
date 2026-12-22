<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

require __DIR__.'/../vendor/autoload.php';

(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

// Диагностика процесса не попадает в HTTP. Код 0 требует обоих ответов.
try {
    DB::selectOne('select 1');
    exit((string) Redis::ping() === 'PONG' ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
