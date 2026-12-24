<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Краткая страница без словарей и общего числа проектов. */
final class ProjectPage extends OA\JsonContent
{
    /** Пустая страница сохраняет метаданные. */
    public function __construct()
    {
        parent::__construct(type: 'object', required: ['data', 'meta'], additionalProperties: false, properties: [
            new OA\Property(property: 'data', type: 'array', maxItems: 100,
                items: new OA\Items(type: 'object', required: ['id', 'name', 'domain'], additionalProperties: false,
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', format: 'int64', minimum: 1, maximum: PHP_INT_MAX),
                        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 150),
                        new OA\Property(property: 'domain', type: 'string', minLength: 1, maxLength: 253),
                    ])),
            new OA\Property(property: 'meta', type: 'object', required: ['page', 'per_page', 'has_more'],
                additionalProperties: false, properties: [
                    new OA\Property(property: 'page', type: 'integer', minimum: 1, maximum: 2147483647),
                    new OA\Property(property: 'per_page', type: 'integer', minimum: 1, maximum: 100),
                    new OA\Property(property: 'has_more', type: 'boolean'),
                ]),
        ], example: '@projectPage');
    }
}
