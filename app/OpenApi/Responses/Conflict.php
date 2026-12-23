<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Конфликт регистрации с кодом для клиента. */
final class Conflict extends OA\Response
{
    /** @param list<string> $codes Допустимые причины для операции. */
    public function __construct(string $description, array $codes)
    {
        parent::__construct(response:409, description:$description,
            content:new OA\JsonContent(type:'object', required:['code','message'], properties:[
                new OA\Property(property:'code', type:'string', enum:$codes),
                new OA\Property(property:'message', type:'string'),
            ]));
    }
}
