<?php

use Opis\JsonSchema\Validator;
use Symfony\Component\HttpFoundation\Response;

/** Проверяем ответ ядра до преобразования JSON-объектов в массивы PHP. */
trait ChecksError
{
    /** Код контроллера сверяем независимо от перечисления в схеме. */
    private function checkError(Response $response, string $path, string $method, int $status, string $code): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $body->code);
        $spec = json_decode(file_get_contents(public_path('openapi.json')), flags: JSON_THROW_ON_ERROR);
        $operation = $spec->paths->{"/api/projects/{project}/$path"}->$method;
        $schema = $operation->responses->$status->content->{'application/json'}->schema;
        self::assertTrue((new Validator())->validate($body, $schema)->isValid(), "$method $path $status");
    }
}
