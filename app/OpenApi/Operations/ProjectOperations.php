<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Failure;
use App\OpenApi\Schemas\ProjectContent;
use App\OpenApi\Schemas\ProjectPage;
use OpenApi\Attributes as OA;

/** Контракт маршрутов ProjectController. */
#[OA\Get(
    path: '/api/projects', operationId: 'listProjects', summary: '@listProjects', description: '@listRules',
    parameters: [
        new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647, default: 1)),
        new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
    ],
    responses: [
        new OA\Response(response: 200, description: '@pageResult', content: new ProjectPage()),
        new OA\Response(response: 422, description: '@pageError', content: new OA\JsonContent(
            type: 'object', required: ['message', 'errors'], additionalProperties: false,
            properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'errors', type: 'object', minProperties: 1, additionalProperties: false,
                    properties: [
                        new OA\Property(property: 'page', type: 'array', minItems: 1, items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'per_page', type: 'array', minItems: 1, items: new OA\Items(type: 'string')),
                    ]),
            ], example: '@invalidPage',
        )),
    ],
)]
#[OA\Get(
    path: '/api/projects/{project}', operationId: 'showProject', summary: '@showProject',
    parameters: [new PathId('project')],
    responses: [
        new OA\Response(response: 200, description: '@dictionary', content: new ProjectContent(true)),
        new Failure(404, '@projectMissing', 'missing'),
    ],
)]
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
