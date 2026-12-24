<?php

/**
 * CI сразу после Compose, до ручных миграций, через настоящий HTTP создаёт проект, отправляет файлы и ждёт worker Redis.
 * Повтор возвращает прежний ID и Location, конфликт не меняет выбранный импорт.
 * Проверяем схемы OpenAPI и завершение шести пар в каждом из двух замеров. Созданные данные остаются в БД.
 */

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

/** Проверяем реальные заголовки. Для регистрации и повтора сверяем Location с адресом состояния. */
function checkHeaders(array $headers, int $status, object $response, ?string $location = null): void
{
    $messages = require __DIR__.'/../resources/diagnostics.ru.php';
    if (!str_contains($headers[0], " $status ")) {
        throw new LogicException(sprintf($messages['status'], $status, $headers[0]));
    }
    if (!preg_grep('~^Content-Type: application/json(?:;|$)~i', $headers)) {
        throw new LogicException($messages['header']);
    }
    if ($location !== null && (($response->headers->Location->schema->type ?? null) !== 'string'
        || !in_array("Location: $location", $headers, true))) {
        throw new LogicException(sprintf($messages['schema'], $status, 'Location'));
    }
}

// Даже при правильном описании заголовка повтор может вернуть чужую ссылку или потерять её.
foreach (['imports','runs'] as $resource) {
    $repeat = $spec->paths->{"/api/projects/{project}/$resource"}->post->responses->{200};
    $expectedPath = "/api/projects/1/$resource/1";
    foreach ([[], ["Location: /api/projects/2/$resource/1"]] as $headers) {
        try {
            checkHeaders(['HTTP/1.1 200 OK','Content-Type: application/json', ...$headers], 200, $repeat, $expectedPath);
        } catch (LogicException) {
            continue;
        }
        throw new LogicException(sprintf($messages['schema'], 200, 'Location'));
    }
}

// Примеры регистрации показывают один снимок. Фактический прогресс зависит от worker.
foreach ($spec->paths as $item) {
    foreach (['get','post'] as $method) {
        foreach ($item->$method->responses ?? [] as $code => $response) {
            $json = $response->content->{'application/json'} ?? null;
            if ($json && property_exists($json, 'example')) {
                $schema = json_decode(json_encode($json->schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
                schemaTypes($schema);
                if (!$validator->validate($json->example, $schema)->isValid()) {
                    throw new LogicException(sprintf($messages['schema'], $code, 'example'));
                }
            }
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
    checkHeaders($http_response_header, $status, $post->responses->$status);

    $actual = json_decode($body, flags: JSON_THROW_ON_ERROR);
    $response = $post->responses->$status->content->{'application/json'};
    schemaTypes($response->schema);
    if (!$validator->validate($actual, $response->schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $status, 'response'));
    }
    $expected = $response->example;
    if ($status === 201) {
        $project = $actual->data->id;
        $created = $actual;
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

// На локальном стенде только что созданный проект должен быть первым.
foreach ([
    ['/api/projects', '?per_page=1', 200],
    ['/api/projects', '?per_page=101', 422],
    ['/api/projects/{project}', "/$project", 200],
    ['/api/projects/{project}', '/0', 404],
] as [$path, $suffix, $status]) {
    $response = $spec->paths->$path->get->responses->$status;
    $context = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true, 'header' => 'Accept: application/json']]);
    $body = file_get_contents('http://127.0.0.1:8000/api/projects'.$suffix, false, $context);
    checkHeaders($http_response_header, $status, $response);
    $actual = json_decode($body, flags: JSON_THROW_ON_ERROR);
    $json = $response->content->{'application/json'};
    schemaTypes($json->schema);
    if (!$validator->validate($actual, $json->schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $status, $path));
    }
    $matches = match (true) {
        $status !== 200 => $actual == $json->example,
        $path === '/api/projects' => $actual->data[0]->id === $project,
        default => $actual == $created,
    };
    if (!$matches) {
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
$weather = json_decode(file_get_contents(__DIR__.'/Parser/weather.json'), flags: JSON_THROW_ON_ERROR);
[$first, $second, $third] = $weather->forecast;
// Второй импорт нужен для воспроизводимого конфликта замера независимо от скорости worker.
foreach ([[$key, 202], [$key, 200], [$key, 409], [$key.'-2', 202]] as [$uploadKey, $expectedStatus]) {
    $text = $expectedStatus === 409 ? 'other' : "$first\n\n$second\n$third";
    if ($uploadKey !== $key) {
        $text = "$third\n$weather->airline\n$third";
    }
    $context = stream_context_create(['http'=>[
        'method'=>'POST', 'timeout'=>6, 'ignore_errors'=>true,
        'header'=>['Content-Type: multipart/form-data; boundary=example', 'Idempotency-Key: '.$uploadKey],
        'content'=>"--example\r\nContent-Disposition: form-data; name=\"file\"; filename=\"demo.txt\"\r\n\r\n$text\r\n--example--\r\n",
    ]]);
    $body = file_get_contents("$base/api/projects/$project/imports", false, $context);
    $actual = json_decode($body, flags: JSON_THROW_ON_ERROR);
    $schema = $upload->responses->$expectedStatus->content->{'application/json'}->schema;
    if (!str_contains($http_response_header[0], " $expectedStatus ") || !$validator->validate($actual, $schema)->isValid()) {
        throw new LogicException(sprintf($messages['schema'], $expectedStatus, 'response'));
    }
    checkHeaders($http_response_header, $expectedStatus, $upload->responses->$expectedStatus,
        $expectedStatus !== 409 ? "/api/projects/$project/imports/".$actual->data->id : null);
    if ($uploadKey !== $key) {
        $otherId = $actual->data->id;
        continue;
    }
    if ($expectedStatus === 202) {
        $id = $actual->data->id;
        $url = "/api/projects/$project/imports/$id";
    }
    if ($expectedStatus !== 409 && ($actual->data->project_id !== $project || $actual->data->id !== $id || $actual->data->status_url !== $url)) {
        throw new LogicException($messages['body']);
    }
}

$schema = $status->responses->{'200'}->content->{'application/json'}->schema;
schemaTypes($schema);
$deadline = hrtime(true) + 15_000_000_000;
do {
    usleep(200000);
    $actual = json_decode(file_get_contents($base.$url), flags: JSON_THROW_ON_ERROR);
    checkHeaders($http_response_header, 200, $status->responses->{200});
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
foreach ([202,200,409] as $code) {
    if ($code === 409) {
        $body->import_id = $otherId;
    }
    $context = stream_context_create(['http'=>[
        'method'=>'POST', 'timeout'=>6, 'ignore_errors'=>true,
        'header'=>['Content-Type: application/json','Accept: application/json','Idempotency-Key: '.$key],
        'content'=>json_encode($body),
    ]]);
    $result = json_decode(file_get_contents("$base/api/projects/$project/runs", false, $context), flags: JSON_THROW_ON_ERROR);
    $schema = $start->responses->$code->content->{'application/json'}->schema;
    if ($code === 409) {
        checkHeaders($http_response_header, $code, $start->responses->$code);
        if (!$validator->validate($result, $schema)->isValid() || $result->code !== 'idempotency_conflict') {
            throw new LogicException($messages['body']);
        }
        continue;
    }
    schemaTypes($schema);
    $runId ??= $result->data->id;
    $url = "/api/projects/$project/runs/$runId";
    checkHeaders($http_response_header, $code, $start->responses->$code, $url);
    if (!$validator->validate($result,$schema)->isValid()
        || $result->data->report_url !== "$url/report"
        || $result->data->project_id !== $project || $result->data->id !== $runId || $result->data->status_url !== $url || $result->data->import_id !== $id) {
        throw new LogicException($messages['body']);
    }
}
$deadline = hrtime(true) + 20_000_000_000;
$schema = $read->responses->{'200'}->content->{'application/json'}->schema;
schemaTypes($schema);
do {
    usleep(100000);
    $result = json_decode(file_get_contents($base.$url), flags: JSON_THROW_ON_ERROR);
    checkHeaders($http_response_header, 200, $read->responses->{200});
    $r = $result->data;
    if (!$validator->validate($result,$schema)->isValid() || hrtime(true)>$deadline || $r->project_id !== $project || $r->id !== $runId || $r->expected !== 6
        || $r->pending+$r->in_progress+$r->succeeded+$r->failed+$r->unknown !== 6) {
        throw new LogicException($messages['body']);
    }
} while (in_array($r->status,['queued','running'],true));
if ($r->status !== 'completed' || $r->succeeded !== 6) {
    throw new LogicException($messages['body']);
}

// Проверяем настоящий HTTP после фиксации разбора, которая следует за succeeded.
$report = $spec->paths->{$path.'/{run}/report'}->get;
$schema = $report->responses->{200}->content->{'application/json'}->schema;
schemaTypes($schema);
// Три прогноза и отдельный пример README с повтором строки и настоящим названием.
foreach ([[$runId,0,0], [null,1,0.3333]] as [$target,$hits,$visibility]) {
    $deadline = hrtime(true)+25_000_000_000;
    if (!$target) {
        // Второй импорт может ещё обрабатываться.
        do {
            $source = json_decode(file_get_contents("$base/api/projects/$project/imports/$otherId"));
            if (hrtime(true)>$deadline) {
                throw new LogicException($messages['body']);
            }
            usleep(100000);
        } while ($source->data->status !== 'ready');
        $context = stream_context_create(['http'=>[
            'method'=>'POST','timeout'=>6,'header'=>['Content-Type: application/json','Accept: application/json','Idempotency-Key: '.$key.'-2'],
            'content'=>json_encode(['import_id'=>$otherId]),
        ]]);
        $target = json_decode(file_get_contents("$base/api/projects/$project/runs",false,$context))->data->id;
    }
    do {
        usleep(100000);
        $result = json_decode(file_get_contents("$base/api/projects/$project/runs/$target/report"));
        checkHeaders($http_response_header,200,$report->responses->{200});
        if (!$validator->validate($result,$schema)->isValid() || hrtime(true)>$deadline) {
            throw new LogicException($messages['body']);
        }
    } while ($result->data->summary->is_partial);
    $primary = $result->data->providers[0];
    if ($result->data->summary->analyzed !== 6
        || $primary->analyzed !== 3 || $primary->brand_hits !== $hits || $primary->visibility !== $visibility) {
        throw new LogicException($messages['body']);
    }
}

// После обоих отчётов новые импорт и замер должны открываться с первой страницы.
foreach (['imports'=>$otherId,'runs'=>$target] as $resource=>$latest) {
    $response = $spec->paths->{"/api/projects/{project}/$resource"}->get->responses->{200};
    $page = json_decode(file_get_contents("$base/api/projects/$project/$resource?per_page=1"), flags:JSON_THROW_ON_ERROR);
    checkHeaders($http_response_header, 200, $response);
    if (!$validator->validate($page, $response->content->{'application/json'}->schema)->isValid()
        || !$page->meta->has_more || count($page->data) !== 1 || $page->data[0]->id !== $latest
        || $page->data[0]->status !== ($resource === 'runs' ? 'completed' : 'ready')) {
        throw new LogicException($messages['body']);
    }
}

$context = stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>6]]);
$missing = json_decode(file_get_contents("$base/api/projects/$project/runs/".PHP_INT_MAX.'/report',false,$context));
checkHeaders($http_response_header,404,$report->responses->{404});
if (!$validator->validate($missing,$report->responses->{404}->content->{'application/json'}->schema)->isValid()) {
    throw new LogicException($messages['body']);
}
