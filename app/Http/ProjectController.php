<?php

namespace App\Http;

use App\Projects\CreateProject;
use App\Projects\ReadProjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Создание, список и просмотр независимых словарей. */
final class ProjectController
{
    /** Ограничиваем номер страницы до расчёта смещения даже при размере 100. */
    public function index(Request $request, ReadProjects $projects): JsonResponse
    {
        $messages = require resource_path('projects.ru.php');
        $query = $request->query();
        $errors = [];
        foreach (['page' => 2147483647, 'per_page' => 100] as $key => $max) {
            if (array_key_exists($key, $query) && filter_var($query[$key], FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => $max]]) === false) {
                $errors[$key] = [$messages[$key]];
            }
        }
        if ($errors) {
            return response()->json(['message' => $messages['message'], 'errors' => $errors], 422);
        }

        return response()->json($projects->page((int) ($query['page'] ?? 1), (int) ($query['per_page'] ?? 20)));
    }

    /** Проверяем строку здесь, чтобы даже при переполнении вернуть общий JSON ошибки проекта. */
    public function show(string $project, ReadProjects $projects): JsonResponse
    {
        $data = preg_match('~^'.PositiveBigint::pattern().'$~D', $project) ? $projects->find((int) $project) : null;
        if ($data === null) {
            return response()->json(['code' => 'missing', 'message' => (require resource_path('projects.ru.php'))['missing']], 404);
        }

        return response()->json(['data' => $data]);
    }

    /** Отдаём ID только после завершения транзакции. */
    public function __invoke(ProjectRequest $request, CreateProject $create): JsonResponse
    {
        return response()->json(['data' => $create($request->members())], 201);
    }
}
