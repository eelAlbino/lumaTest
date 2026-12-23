<?php

// Общий ключ для init, app, dispatcher и worker. Блокируем отдельный файл, чтобы
// одновременные старты видели один полностью записанный ключ.
if ($argc < 2) {
    exit(1);
}

umask(0077);
$path = '/run/luma/key';
$lock = fopen($path.'.lock', 'c');

try {
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException();
    }

    if (!file_exists($path)) {
        $key = 'base64:'.base64_encode(random_bytes(32));
        if (file_put_contents($path.'.tmp', $key) !== strlen($key) || !rename($path.'.tmp', $path)) {
            throw new RuntimeException();
        }
    }

    // Не заменяем повреждённый ключ, иначе потеряем подписи заданий.
    $key = file_get_contents($path);
    if (!is_string($key) || !preg_match('~^base64:[A-Za-z0-9+/]{43}=$~D', $key)) {
        throw new RuntimeException();
    }
    fclose($lock);
    if (!putenv('APP_KEY='.$key)) {
        throw new RuntimeException();
    }
} catch (RuntimeException) {
    $messages = require __DIR__.'/../resources/diagnostics.ru.php';
    fwrite(STDERR, $messages['key'].PHP_EOL);
    exit(1);
}

// Сигналы Docker должны приходить непосредственно серверу или worker.
pcntl_exec('/usr/bin/env', array_slice($argv, 1));
exit(1);
