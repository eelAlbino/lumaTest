<?php

use PHPUnit\Framework\TestCase;

/** Проверяем опубликованный JSON независимо от каталога и генератора, без сети и БД. */
final class SchemaTextTest extends TestCase
{
    /** Обходим только контракт. Пример может сам содержать поля schema или description. */
    public function test_schema_text(): void
    {
        $paths = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), flags: JSON_THROW_ON_ERROR)->paths;
        foreach ($paths as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $where = "$method $path";
                foreach ($operation->parameters ?? [] as $param) {
                    $this->parameter($param, "$where $param->name");
                }
                foreach ($operation->requestBody->content ?? [] as $media) {
                    $this->schema($media->schema, "$where request");
                }
                foreach ($operation->responses as $status => $response) {
                    foreach ($response->headers ?? [] as $name => $header) {
                        $this->parameter($header, "$where $status $name");
                    }
                    foreach ($response->content ?? [] as $media) {
                        $this->schema($media->schema, "$where $status");
                    }
                }
            }
        }
    }

    /** Swagger UI показывает описание самого параметра отдельно от его схемы. */
    private function parameter(object $param, string $where): void
    {
        $this->russian($param->description ?? null, $where);
        $this->schema($param->schema, $where);
    }

    /** Рекурсивно проверяем объекты, словари, массивы и все ветви объединений. */
    private function schema(object $schema, string $where): void
    {
        $this->russian($schema->title ?? null, "$where title");
        $this->russian($schema->description ?? null, "$where description");
        self::assertNotSame(trim($schema->title), trim($schema->description), $where);
        foreach (['properties', 'oneOf', 'anyOf', 'allOf'] as $group) {
            foreach ($schema->$group ?? [] as $key => $child) {
                $this->schema($child, "$where.$group.$key");
            }
        }
        foreach (['items', 'additionalProperties'] as $key) {
            if (is_object($schema->$key ?? null)) {
                $this->schema($schema->$key, "$where.$key");
            }
        }
    }

    /** Кириллица исключает пустые строки, проверка ключа ловит и частичную подстановку. */
    private function russian(mixed $value, string $where): void
    {
        self::assertIsString($value, $where);
        self::assertMatchesRegularExpression('/\p{Cyrillic}/u', $value, $where);
        self::assertStringNotContainsString('@', $value, $where);
    }
}
