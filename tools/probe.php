<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Predis\PredisException;

require __DIR__.'/../vendor/autoload.php';

(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

// Пишем этап до вызова, чтобы различать зависания. Код 2 означает отказ зависимости. Исключения драйверов могут содержать DSN.
try {
    fwrite(STDOUT, "postgres\n");
    DB::selectOne('select 1');
    fwrite(STDOUT, "redis\n");
    exit((string) Redis::ping() === 'PONG' ? 0 : 2);
} catch (PDOException|PredisException) {
    exit(2);
} catch (Throwable) {
    exit(1);
}
