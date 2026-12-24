<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Валидация страницы может вернуть обе ошибки одновременно. */
final class PageError extends OA\Response
{
    /** Имена неверных полей ограничены параметрами страницы. */
    public function __construct()
    {
        parent::__construct(response:422, description:'@pageError', content:new OA\JsonContent(
            type:'object', required:['message','errors'], additionalProperties:false, properties:[
                new OA\Property(property:'message', type:'string'),
                new OA\Property(property:'errors', type:'object', minProperties:1, additionalProperties:false,
                    properties:[
                        new OA\Property(property:'page', type:'array', minItems:1, items:new OA\Items(type:'string')),
                        new OA\Property(property:'per_page', type:'array', minItems:1, items:new OA\Items(type:'string')),
                    ]),
            ], example:'@invalidPage',
        ));
    }
}
