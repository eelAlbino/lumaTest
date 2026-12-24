<?php

use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\TestCase;

/** Реальный реестр после загрузки Laravel. HTTP и подключения к сервисам здесь не нужны. */
final class OpenApiTest extends TestCase
{
    /**
     * По независимой таблице успешных ответов, повторов и ошибок ищем JSON-схему для каждого статуса.
     * Для 200 и 202 при регистрации обязателен строковый Location.
     */
    public function test_response_coverage(): void
    {
        $paths = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'))->paths;
        $missing = [];
        foreach ([
            '/api/ready'=>['get'=>[200,503]],
            '/api/projects'=>['post'=>[201,422], 'get'=>[200,422]],
            '/api/projects/{project}'=>['get'=>[200,404]],
            '/api/projects/{project}/imports'=>['get'=>[200,404,422],'post'=>[200,202,404,409,413,422,503]],
            '/api/projects/{project}/imports/{import}'=>['get'=>[200,404]],
            '/api/projects/{project}/runs'=>['get'=>[200,404,422],'post'=>[200,202,404,409,422,503]],
            '/api/projects/{project}/runs/{run}/report'=>['get'=>[200,404]],
            '/api/projects/{project}/runs/{run}'=>['get'=>[200,404]],
        ] as $path => $methods) {
            foreach ($methods as $method => $statuses) {
                foreach ($statuses as $status) {
                    $response = $paths->$path->$method->responses->$status ?? null;
                    if (!isset($response->content->{'application/json'}->schema)) {
                        $missing[] = "$method $path $status schema";
                    }
                    if ($method === 'post' && in_array($status, [200,202], true)
                        && (($response->headers->Location->schema->type ?? null) !== 'string'
                            || !($response->headers->Location->required ?? false))) {
                        $missing[] = "$method $path $status Location";
                    }
                }
            }
        }
        self::assertSame([], $missing);
    }

    /**
     * Для импорта и замера берём примеры ошибок кроме 409. Схема должна принять оригинал и отвергнуть
     * пропуск поля, неверный тип и неизвестный код. У 422 замера отдельно портим вложенный список
     * сообщений.
     */
    public function test_error_examples(): void
    {
        $paths = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'))->paths;
        $validator = new Opis\JsonSchema\Validator();
        foreach ($paths as $path => $item) {
            if (!str_contains($path, '{project}')) {
                continue;
            }
            foreach ($item as $method => $operation) {
                foreach ($operation->responses as $status => $response) {
                    if ($status < 400 || $status == 409) {
                        continue;
                    }
                    $json = $response->content->{'application/json'};
                    self::assertTrue($validator->validate($json->example, $json->schema)->isValid());
                    if ($method === 'get' && $status == 422) {
                        foreach (['message','errors'] as $field) {
                            $broken = clone $json->example;
                            unset($broken->$field);
                            self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                        }
                        $broken = clone $json->example;
                        $broken->errors = (object) ['page'=>[42]];
                        self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                        continue;
                    }
                    $fields = ['code','message'];
                    if ($status == 422 && str_ends_with($path, '/runs')) {
                        $fields[] = 'errors';
                        $broken = clone $json->example;
                        $broken->errors = (object) ['import_id'=>[42]];
                        self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                    }
                    foreach ($fields as $field) {
                        $broken = clone $json->example;
                        unset($broken->$field);
                        self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                        $broken->$field = 42;
                        self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                    }
                    $broken = clone $json->example;
                    $broken->code = 'unexpected';
                    self::assertFalse($validator->validate($broken, $json->schema)->isValid());
                }
            }
        }
    }

    /**
     * Сопоставляем реестр Laravel и OpenAPI в обе стороны без автоматического HEAD. Ожидаем разрешимые
     * ссылки, уникальные operationId и точное совпадение имён параметров пути, включая пути без ID.
     */
    public function test_public_routes_match_document(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        try {
            $routes = [];
            foreach ($app['router']->getRoutes() as $route) {
                if (!preg_match('~^api(?:/|$)~', $route->uri())) {
                    continue;
                }
                foreach ($route->methods() as $method) {
                    if ($method === 'HEAD' && in_array('GET', $route->methods(), true)) {
                        continue;
                    }
                    $routes[] = "$method /".$route->uri();
                }
            }
            $spec = json_decode(file_get_contents(public_path('openapi.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->checkReferences($spec, $spec);
            $ids = $operations = [];
            foreach ($spec['paths'] as $path => $item) {
                $item = $this->resolve($spec, $item);
                $common = $this->parameters($spec, $item);
                preg_match_all('/\{([^}]+)\}/', $path, $matches);
                sort($matches[1]);
                foreach ($item as $method => $operation) {
                    if (!in_array($method, ['get','put','post','delete','options','head','patch','trace'], true)) {
                        continue;
                    }
                    $ids[] = $operation['operationId'];
                    // Операция может переопределить пару (in, name) уровня пути.
                    $parameters = $this->parameters($spec, $operation) + $common;
                    $names = array_column(array_filter($parameters, fn ($p) => $p['in'] === 'path'), 'name');
                    sort($names);
                    self::assertSame($matches[1], $names, "$method $path");
                    $operations[] = strtoupper($method).' '.$path;
                }
            }
            self::assertSame(array_unique($ids), $ids);
            sort($routes);
            sort($operations);
            self::assertSame($routes, $operations);
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
    }

    /** Индекс параметров одного уровня. Повтор внутри уровня недопустим. */
    private function parameters(array $spec, array $owner): array
    {
        $index = [];
        foreach ($owner['parameters'] ?? [] as $parameter) {
            $parameter = $this->resolve($spec, $parameter);
            $key = $parameter['in'].':'.$parameter['name'];
            self::assertArrayNotHasKey($key, $index);
            if ($parameter['in'] === 'path') {
                self::assertTrue($parameter['required'] ?? false, $key);
            }
            $index[$key] = $parameter;
        }
        return $index;
    }

    /** Проверяем также ссылки в телах и ответах. Обходим дерево исходного документа один раз. */
    private function checkReferences(array $spec, array $node): void
    {
        if (isset($node['$ref'])) {
            $this->resolve($spec, $node);
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $this->checkReferences($spec, $child);
            }
        }
    }

    /** Только локальные JSON Pointer. Цепочка ссылок должна привести к объекту. */
    private function resolve(array $spec, array $node): array
    {
        $seen = [];
        while (isset($node['$ref'])) {
            $ref = $node['$ref'];
            self::assertStringStartsWith('#/', $ref);
            self::assertArrayNotHasKey($ref, $seen);
            $seen[$ref] = true;
            $node = $spec;
            foreach (explode('/', rawurldecode(substr($ref, 2))) as $part) {
                $key = strtr($part, ['~1'=>'/', '~0'=>'~']);
                self::assertArrayHasKey($key, $node, $ref);
                $node = $node[$key];
            }
            self::assertIsArray($node);
        }
        return $node;
    }

    /**
     * В опубликованном POST импорта ожидаем предел 16 КиБ. Другой размер или пропуск
     * лимита должен провалить проверку даже после пересборки из изменённого перевода.
     */
    public function test_import_line_limit(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $description = $spec['paths']['/api/projects/{project}/imports']['post']['description'];
        $limit = trim(file_get_contents(__DIR__.'/fixtures/import-line-limit.txt'));
        self::assertStringContainsString($limit, $description);
    }

    /** Сверяем границы параметров Swagger с теми, которые проверяем через HTTP. */
    public function test_project_pagination(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $parameters = $this->parameters($spec, $spec['paths']['/api/projects']['get']);
        foreach (['page' => [1, 2147483647], 'per_page' => [20, 100]] as $key => [$default, $maximum]) {
            $parameter = $parameters['query:'.$key];
            self::assertFalse($parameter['required'] ?? false);
            self::assertSame('integer', $parameter['schema']['type']);
            self::assertSame(1, $parameter['schema']['minimum']);
            self::assertSame($default, $parameter['schema']['default']);
            self::assertSame($maximum, $parameter['schema']['maximum']);
        }
    }
}
