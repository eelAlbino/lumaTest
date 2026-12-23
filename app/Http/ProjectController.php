<?php

namespace App\Http;

use App\Projects\CreateProject;
use Illuminate\Http\JsonResponse;

/** Создание независимого словаря проекта. */
final class ProjectController
{
    /** Отдаём ID только после завершения транзакции. */
    public function __invoke(ProjectRequest $request, CreateProject $create): JsonResponse
    {
        return response()->json(['data' => $create($request->members())], 201);
    }
}
