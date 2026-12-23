<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Ошибка контроллера с единственным допустимым кодом для данного ответа. */
final class Failure extends OA\Response
{
    /** Только валидация замера добавляет обязательный набор ошибок по полям. */
    public function __construct(int $status, string $description, string $code, bool $withErrors = false)
    {
        $fields = [
            new OA\Property(property:'code', type:'string', enum:[$code]),
            new OA\Property(property:'message', type:'string'),
        ];
        if ($withErrors) {
            // При единственном лишнем ключе «0» PHP кодирует словарь как массив.
            $fields[] = new OA\Property(property:'errors', oneOf:[
                new OA\Schema(type:'object', minProperties:1, maxProperties:1,
                    additionalProperties:new OA\AdditionalProperties(type:'array', minItems:1, maxItems:1,
                        items:new OA\Items(type:'string'))),
                new OA\Schema(type:'array', minItems:1, maxItems:1,
                    items:new OA\Items(type:'array', minItems:1, maxItems:1, items:new OA\Items(type:'string'))),
            ]);
        }
        parent::__construct(response:$status, description:$description,
            content:new OA\JsonContent(type:'object', required:array_column($fields, 'property'),
                properties:$fields, additionalProperties:false, example:$description.'Example'));
    }
}
