<?php

namespace App\Http;

use App\Runs\RunProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Оба списка используют границы и метаданные списка проектов. */
final class HistoryController
{
    /** Из импорта читаем только открытые поля, даже при ошибке обработки. */
    public function imports(Request $request, string $project): JsonResponse
    {
        return $this->page($request, $project, static function (int $offset, int $limit) use ($project): array {
            $rows = DB::table('prompt_imports')->where('project_id', $project)->orderByDesc('id')
                ->offset($offset)->limit($limit)
                ->get(['id','project_id','status','imported_count','skipped_count'])->all();
            foreach ($rows as $row) {
                $row->status_url = "/api/projects/$project/imports/$row->id";
            }
            return $rows;
        });
    }

    /** Прогресс без загрузки ответов, попыток и отчётов. */
    public function runs(Request $request, string $project, RunProgress $progress): JsonResponse
    {
        return $this->page($request, $project,
            fn(int $offset, int $limit) => $progress->page((int) $project, $offset, $limit));
    }

    /**
     * Отдельно проверяем проект, чтобы отличить пустую страницу от отсутствующего ID.
     * @param callable(int,int):list<object> $read Смещение и размер с одной строкой для has_more.
     */
    private function page(Request $request, string $project, callable $read): JsonResponse
    {
        $messages = require resource_path('projects.ru.php');
        if (!DB::table('projects')->where('id', $project)->exists()) {
            return response()->json(['code'=>'missing', 'message'=>$messages['missing']], 404);
        }

        $query = $request->query();
        $errors = [];
        foreach (['page'=>2147483647, 'per_page'=>100] as $key=>$max) {
            if (array_key_exists($key, $query) && filter_var($query[$key], FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>1, 'max_range'=>$max]]) === false) {
                $errors[$key] = [$messages[$key]];
            }
        }
        if ($errors) {
            return response()->json(['message'=>$messages['message'], 'errors'=>$errors], 422);
        }

        $page = (int) ($query['page'] ?? 1);
        $size = (int) ($query['per_page'] ?? 20);
        $rows = $read(($page - 1) * $size, $size + 1);
        return response()->json(['data'=>array_slice($rows, 0, $size), 'meta'=>[
            'page'=>$page, 'per_page'=>$size, 'has_more'=>count($rows) > $size,
        ]]);
    }
}
