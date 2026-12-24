<?php

use OpenApi\Generator;

require __DIR__.'/../vendor/autoload.php';

$catalog = require __DIR__.'/../resources/openapi.ru.php';
$catalog += require __DIR__.'/../resources/project-examples.php';
// swagger-php сообщает о конфликте операций предупреждением до сериализации.
set_error_handler(static function (int $level, string $message): never {
    throw new LogicException($message);
}, E_USER_WARNING);
$schema = (new Generator())->setVersion('3.0.3')->generate([__DIR__.'/../app/OpenApi']);
if (!$schema || !$schema->validate()) {
    exit(1);
}

restore_error_handler();
$data = json_decode($schema->toJson(), true, flags: JSON_THROW_ON_ERROR);
require __DIR__.'/schema-text.php';
describeOperations($data['paths'], require __DIR__.'/../resources/openapi-fields.ru.php');
array_walk_recursive($data, static function (&$value) use ($catalog) {
    if (is_string($value) && str_starts_with($value, '@')) {
        $key = substr($value, 1);
        $value = $catalog[$key] ?? throw new LogicException($key);
    }
});

$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
$file = __DIR__.'/../public/openapi.json';
if (($argv[1] ?? null) === '--check') {
    exit(file_get_contents($file) === $json ? 0 : 1);
}
exit(file_put_contents($file, $json) === strlen($json) ? 0 : 1);
