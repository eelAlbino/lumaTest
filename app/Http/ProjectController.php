<?php

namespace App\Http;

use App\Projects\CreateProject;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/** Создание независимого словаря проекта. */
#[OA\Post(
    path: '/api/projects',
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
final class ProjectController
{
    /** Отдаём ID только после завершения транзакции. */
    public function __invoke(ProjectRequest $request, CreateProject $create): JsonResponse
    {
        return response()->json(['data' => $create($request->members())], 201);
    }
}
