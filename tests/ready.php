<?php

/**
 * CI запрашивает /api/ready внутри app. При остановке PostgreSQL или Redis ожидаем
 * 503 и ready=false, после восстановления — 200 и ready=true. Заголовок, тело,
 * пример и схема должны согласоваться с ожиданием, заданным вне приложения.
 */

// Реальный HTTP внутри app. Остановкой зависимостей управляет вызывающая сторона.
$messages = require __DIR__.'/../resources/diagnostics.ru.php';
$status = $argv[1] ?? '';
$expected = match ($status) {
    '200' => ['ready' => true],
    '503' => ['ready' => false],
    default => failTest($messages['usage']),
};

$context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 6]]);
$body = file_get_contents('http://127.0.0.1:8000/api/ready', false, $context);
if ($body === false) {
    failTest($messages['http']);
}

echo $http_response_header[0], PHP_EOL;
if (!str_contains($http_response_header[0], " $status ")) {
    failTest(sprintf($messages['status'], $status, $http_response_header[0]));
}
if (!preg_grep('~^Content-Type: application/json(?:;|$)~i', $http_response_header)) {
    failTest($messages['header']);
}
if (json_decode($body, true) !== $expected) {
    failTest($messages['body']);
}

// Сверяем пример с независимым ожиданием, чтобы одинаковая ошибка
// в документации и контроллере не сделала тест зелёным.
$spec = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
if (($spec['openapi'] ?? null) !== '3.0.3') {
    failTest($messages['spec']);
}

$content = $spec['paths']['/api/ready']['get']['responses'][$status]['content']['application/json'] ?? [];
if (($content['example'] ?? null) !== $expected) {
    failTest(sprintf($messages['example'], $status));
}

$fields = [
    'type' => 'object',
    'required' => ['ready'],
    'properties' => ['ready' => ['type' => 'boolean']],
    'additionalProperties' => false,
];
foreach ($fields as $field => $value) {
    if (($content['schema'][$field] ?? null) !== $value) {
        failTest(sprintf($messages['schema'], $status, $field));
    }
}

/** Завершает сценарий с пояснением для журнала CI. */
function failTest(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}
