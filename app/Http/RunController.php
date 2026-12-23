<?php

namespace App\Http;

use App\Imports\RegisterImport;
use App\Runs\RegisterRun;
use App\Runs\RunProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Проверка HTTP-контракта и перевод ошибок регистрации. */
final class RunController
{
    /** Читаем исходный JSON без преобразования строк в числа. */
    public function store(Request $request, string $project, RegisterRun $register, RunProgress $progress): JsonResponse
    {
        $key = $request->header('Idempotency-Key', '');
        $body = json_decode($request->getContent(), true);
        $field = match (true) {
            count($request->headers->all('Idempotency-Key')) !== 1,
            !preg_match('/'.RegisterImport::KEY.'/D', $key) => 'Idempotency-Key',
            !preg_match('~^application/json(?:;|$)~i', $request->header('Content-Type','')) => 'Content-Type',
            !$request->acceptsJson() => 'Accept',
            !is_int($body['import_id'] ?? null), $body['import_id'] < 1 => 'import_id',
            default => array_key_first(array_diff_key($body, ['import_id'=>true]) + $request->query()),
        };
        if ($field !== null) {
            return $this->error('invalid',422,(string) $field);
        }
        try {
            [$id,$new] = $register((int) $project,$body['import_id'],$key);
            $data = $progress((int) $project,$id);
            return response()->json(['data'=>$data], $new ? 202 : 200, ['Location'=>$data['status_url']]);
        } catch (\OutOfBoundsException) {
            return $this->error('missing',404);
        } catch (\App\Runs\LimitExceeded $e) {
            $code = 'live_request_limit_exceeded';
            return response()->json(['code'=>$code,'message'=>(require resource_path('runs.ru.php'))[$code],
                'required'=>$e->required,'limit'=>$e->limit],422);
        } catch (\UnexpectedValueException) {
            return $this->error('quota_config',503);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(),409);
        } catch (\Throwable) {
            return $this->error('run_unavailable',503);
        }
    }

    /** Не раскрываем наличие замера в другом проекте. */
    public function show(string $project, string $run, RunProgress $progress): JsonResponse
    {
        $data = $progress((int) $project,(int) $run);
        return $data ? response()->json(['data'=>$data]) : $this->error('missing',404);
    }

    /** Только чтение сохранённых данных. */
    public function report(string $project, string $run, \App\Runs\RunReport $report): JsonResponse
    {
        $data = $report((int) $project,(int) $run);
        return $data ? response()->json(['data'=>$data]) : $this->error('missing',404);
    }

    /** Для 422 дополнительно указываем путь ошибки. */
    private function error(string $code, int $status, ?string $field = null): JsonResponse
    {
        $message = (require resource_path('runs.ru.php'))[$code];
        $result = compact('code','message');
        if ($field !== null) {
            $result['errors'] = [$field=>[$message]];
        }
        return response()->json($result,$status);
    }
}
