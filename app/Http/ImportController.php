<?php

namespace App\Http;

use App\Imports\RegisterImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Регистрация не зависит от доступности очереди. */
final class ImportController
{
    /** Отдаём ссылку на состояние только после регистрации. */
    public function store(Request $request, string $project, RegisterImport $register): JsonResponse
    {
        $file = $request->file('file');
        if ($file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_INI_SIZE) {
            return $this->error('large', 413);
        }
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
            return $this->error('storage', 503);
        }
        if (!preg_match('~^multipart/form-data(?:;|$)~i', $request->header('Content-Type', ''))
            || !$file instanceof UploadedFile || !$file->isValid()
            || $request->input() || array_keys($request->allFiles()) !== ['file']
            || count($request->headers->all('Idempotency-Key')) !== 1) {
            return $this->error('invalid', 422);
        }

        try {
            [$row, $new] = $register($project, $request->header('Idempotency-Key'), $file->getPathname());
        } catch (\InvalidArgumentException) {
            return $this->error('invalid', 422);
        } catch (\LengthException) {
            return $this->error('large', 413);
        } catch (\DomainException) {
            return $this->error('idempotency_conflict', 409);
        } catch (\OutOfBoundsException) {
            return $this->error('missing', 404);
        } catch (\Throwable) {
            return $this->error('storage', 503);
        }

        $url = "/api/projects/$project/imports/$row->id";
        return response()->json(['data'=>[
            'id'=>$row->id, 'project_id'=>$row->project_id, 'status'=>$row->status, 'status_url'=>$url,
        ]], $new ? 202 : 200, ['Location'=>$url]);
    }

    /** Один снимок прогресса без текста и пути. */
    public function show(string $project, string $import): JsonResponse
    {
        $row = DB::table('prompt_imports')->where('project_id', $project)->where('id', $import)->first();
        if (!$row) {
            return $this->error('missing', 404);
        }
        return response()->json(['data'=>[
            'id'=>$row->id, 'project_id'=>$row->project_id, 'status'=>$row->status,
            'imported_count'=>$row->imported_count, 'skipped_count'=>$row->skipped_count,
            'error'=>$row->error_code ? [
                'code'=>$row->error_code, 'line'=>$row->error_line,
                'message'=>(require resource_path('imports.ru.php'))[$row->error_code],
            ] : null,
        ]]);
    }

    /** Стабильный код для клиента, исключения остаются внутри приложения. */
    private function error(string $code, int $status): JsonResponse
    {
        return response()->json(['code'=>$code, 'message'=>(require resource_path('imports.ru.php'))[$code]], $status);
    }
}
