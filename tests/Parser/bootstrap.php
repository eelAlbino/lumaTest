<?php

use App\Projects\Dictionary;

// Изолированный запуск без Laravel, БД и Composer.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        require dirname(__DIR__, 2).'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
    }
});

/** Загружает только синтетические данные. */
function fixture(string $file): array
{
    return json_decode(file_get_contents(__DIR__.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
}

/** Подмена чтения 029. Номер варианта внутри участника начинается с нуля для основного имени. */
function prepare(array $participants): array
{
    $rows = [];
    foreach ($participants as $p) {
        foreach ([$p['name'], ...$p['aliases']] as $i => $name) {
            $rows[] = [$p['id'], Dictionary::domain($p['domain']), $p['id'].'-'.$i,
                Dictionary::name($name)['name_key'], $i === 0];
        }
    }

    return $rows;
}

/** Строгое сравнение даже без zend.assertions. */
function check(mixed $expected, mixed $actual, string $case): void
{
    if ($expected !== $actual) {
        throw new LogicException(json_encode([$case, $expected, $actual], JSON_UNESCAPED_UNICODE));
    }
}
