<?php

// Реальный HTTP внутри app. Остановкой зависимостей управляет вызывающая сторона.
$expected = match ($argv[1]) {
    '200' => ['ready' => true],
    '503' => ['ready' => false],
};
$context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 6]]);
$body = file_get_contents('http://127.0.0.1:8000/api/ready', false, $context);
if ($body === false) {
    exit(1);
}
echo $http_response_header[0], PHP_EOL;
if (!str_contains($http_response_header[0], " $argv[1] ") || json_decode($body, true) !== $expected) {
    exit(1);
}
$schema = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
$content = $schema['paths']['/api/ready']['get']['responses'][$argv[1]]['content']['application/json'];
if ($schema['openapi'] !== '3.0.3'
    || $content['example'] !== $expected
    || $content['schema']['type'] !== 'object'
    || $content['schema']['required'] !== ['ready']
    || $content['schema']['properties']['ready']['type'] !== 'boolean'
    || $content['schema']['additionalProperties'] !== false
    || !preg_grep('~^Content-Type: application/json\b~i', $http_response_header)) {
    exit(1);
}
