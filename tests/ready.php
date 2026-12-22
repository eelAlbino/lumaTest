<?php

// Реальный HTTP внутри app. Остановкой зависимостей управляет вызывающая сторона.
$expected = match ($argv[1]) {
    '200' => ['ready' => true],
    '503' => ['ready' => false],
};
$context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 6]]);
$body = file_get_contents('http://127.0.0.1:8000/api/ready', false, $context);
echo $http_response_header[0], PHP_EOL;
if (!str_contains($http_response_header[0], " $argv[1] ") || json_decode($body, true) !== $expected) {
    exit(1);
}
