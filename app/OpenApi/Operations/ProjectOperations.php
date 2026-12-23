<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Schemas\ProjectContent;
use OpenApi\Attributes as OA;

/** Контракт маршрутов ProjectController. */
#[OA\Post(
    path: '/api/projects', operationId:'f662bdd735ad7f6fdff783466f298bb3',
    summary: '@projects',
    description: '@rules',
    requestBody: new OA\RequestBody(required: true, content: new ProjectContent(false)),
    responses: [
        new OA\Response(response: 201, description: '@success', content: new ProjectContent(true)),
        new OA\Response(response: 422, description: '@failure', content: new OA\JsonContent(
            type: 'object', required: ['message', 'errors'], additionalProperties: false,
            properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'errors', type: 'object', minProperties: 1,
                    additionalProperties: new OA\AdditionalProperties(type: 'array', minItems: 1,
                        items: new OA\Items(type: 'string'))),
            ], example: '@invalid',
        )),
    ],
)]
final class ProjectOperations
{
}
