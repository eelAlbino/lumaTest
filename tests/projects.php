<?php

use Opis\JsonSchema\Validator;

require __DIR__.'/../vendor/autoload.php';

// Сквозная проверка в app создаёт один проект. БД не очищаем.
$messages = require __DIR__.'/../resources/diagnostics.ru.php';
$spec = json_decode(file_get_contents(__DIR__.'/../public/openapi.json'), flags: JSON_THROW_ON_ERROR);
$post = $spec->paths->{'/api/projects'}->post;
$request = $post->requestBody->content->{'application/json'};
$validator = new Validator();
$validator->parser()->setOption('allowFormats', false);

/** Переводим nullable OpenAPI 3.0 в эквивалент JSON Schema только для проверки. */
function schemaTypes(object $schema): void
{
    if ($schema->nullable ?? false) {
        $schema->type = [$schema->type, 'null'];
    }
    foreach ($schema as $value) {
        if (is_object($value)) {
            schemaTypes($value);
        }
    }
}

schemaTypes($request->schema);
foreach (['create' => 201, 'collision' => 422] as $example => $status) {
    $input = $request->examples->$example->value;
    if (!$validator->validate($input, $request->schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $status, 'request'));
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 6, 'ignore_errors' => true,
        'header' => ['Content-Type: application/json', 'Accept: application/json'],
        'content' => json_encode($input, JSON_THROW_ON_ERROR),
    ]]);
    $body = file_get_contents('http://127.0.0.1:8000/api/projects', false, $context);
    echo $http_response_header[0], PHP_EOL;
    if (!str_contains($http_response_header[0], " $status ")) {
        throw new LogicException(sprintf($messages['status'], $status, $http_response_header[0]));
    }
    if (!preg_grep('~^Content-Type: application/json(?:;|$)~i', $http_response_header)) {
        throw new LogicException($messages['header']);
    }

    $actual = json_decode($body, flags: JSON_THROW_ON_ERROR);
    $response = $post->responses->$status->content->{'application/json'};
    schemaTypes($response->schema);
    if (!$validator->validate($actual, $response->schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $status, 'response'));
    }
    $expected = $response->example;
    if ($status === 201) {
        $project = $actual->data->id;
        $expected->data->id = $actual->data->id;
        $expected->data->brand->id = $actual->data->brand->id;
        foreach ($expected->data->competitors as $i => $item) {
            $item->id = $actual->data->competitors[$i]->id;
        }
        // Контроль чувствительности проверки к несовместимой схеме и границам bigint.
        $id = $response->schema->properties->data->properties->id;
        $incompatible = json_decode(json_encode($response->schema));
        $incompatible->properties->data->properties->id->type = 'string';
        if ($id->maximum !== PHP_INT_MAX || $id->minimum !== 1
            || $validator->validate($actual, $incompatible)->isValid()) {
            throw new LogicException(sprintf($messages['schema'], $status, 'id'));
        }
    }
    if (json_encode($actual) !== json_encode($expected)) {
        throw new LogicException($messages['body']);
    }
}

// Реальная отправка multipart из app, диспетчер и worker на общей очереди.
// Проверяем ответы по схемам с независимым эталоном счётчиков.
$path = '/api/projects/{project}/imports';
$upload = $spec->paths->$path->post;
$status = $spec->paths->{$path.'/{import}'}->get;
$base = 'http://127.0.0.1:8000';
$key = bin2hex(random_bytes(12));
foreach ([202, 200, 409] as $expectedStatus) {
    $text = $expectedStatus === 409 ? 'other' : "a\n\n0\na";
    $context = stream_context_create(['http'=>[
        'method'=>'POST', 'timeout'=>6, 'ignore_errors'=>true,
        'header'=>['Content-Type: multipart/form-data; boundary=example', 'Idempotency-Key: '.$key],
        'content'=>"--example\r\nContent-Disposition: form-data; name=\"file\"; filename=\"demo.txt\"\r\n\r\n$text\r\n--example--\r\n",
    ]]);
    $body = file_get_contents("$base/api/projects/$project/imports", false, $context);
    $actual = json_decode($body, flags: JSON_THROW_ON_ERROR);
    $schema = $upload->responses->$expectedStatus->content->{'application/json'}->schema;
    if (!str_contains($http_response_header[0], " $expectedStatus ") || !$validator->validate($actual, $schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $expectedStatus, 'response'));
    }
    if ($expectedStatus === 202) {
        $id = $actual->data->id;
        $url = "/api/projects/$project/imports/$id";
    }
    if ($expectedStatus !== 409 && ($actual->data->id !== $id || $actual->data->status_url !== $url)) {
        throw new LogicException($messages['body']);
    }
}

$schema = $status->responses->{'200'}->content->{'application/json'}->schema;
schemaTypes($schema);
$deadline = hrtime(true) + 15_000_000_000;
do {
    usleep(200000);
    $actual = json_decode(file_get_contents($base.$url), flags: JSON_THROW_ON_ERROR);
    if (!$validator->validate($actual, $schema)->isValid() || hrtime(true) > $deadline) {
        throw new LogicException($messages['body']);
    }
} while (in_array($actual->data->status, ['pending','processing'], true));
$expected = $status->responses->{'200'}->content->{'application/json'}->example;
$expected->data->id = $id;
$expected->data->project_id = $project;
if ($actual != $expected) {
    throw new LogicException($messages['body']);
}

// Один и тот же ключ допустим для импорта и запуска. Проверяем реальные ответы по OpenAPI.
$path = '/api/projects/{project}/runs';
$start = $spec->paths->$path->post;
$read = $spec->paths->{$path.'/{run}'}->get;
$body = (object) ['import_id'=>$id];
if (!$validator->validate($body, $start->requestBody->content->{'application/json'}->schema)->isValid()) {
    throw new LogicException($messages['body']);
}
foreach ([202,200] as $code) {
    $context = stream_context_create(['http'=>[
        'method'=>'POST', 'timeout'=>6, 'ignore_errors'=>true,
        'header'=>['Content-Type: application/json','Accept: application/json','Idempotency-Key: '.$key],
        'content'=>json_encode($body),
    ]]);
    $result = json_decode(file_get_contents("$base/api/projects/$project/runs", false, $context), flags: JSON_THROW_ON_ERROR);
    $schema = $start->responses->$code->content->{'application/json'}->schema;
    $runId ??= $result->data->id;
    $url = "/api/projects/$project/runs/$runId";
    if (!str_contains($http_response_header[0], " $code ") || !$validator->validate($result,$schema)->isValid()
        || $result->data->id !== $runId || $result->data->status_url !== $url || $result->data->import_id !== $id) {
        throw new LogicException($messages['body']);
    }
}
$deadline = hrtime(true) + 20_000_000_000;
$schema = $read->responses->{'200'}->content->{'application/json'}->schema;
do {
    usleep(100000);
    $result = json_decode(file_get_contents($base.$url), flags: JSON_THROW_ON_ERROR);
    $r = $result->data;
    if (!$validator->validate($result,$schema)->isValid() || hrtime(true)>$deadline || $r->expected !== 6
        || $r->pending+$r->in_progress+$r->succeeded+$r->failed+$r->unknown !== 6) {
        throw new LogicException($messages['body']);
    }
} while (in_array($r->status,['queued','running'],true));
if ($r->status !== 'completed' || $r->succeeded !== 6) {
    throw new LogicException($messages['body']);
}
