<?php

namespace App\Http;

use App\Imports\RegisterImport;
use App\Runs\RegisterRun;
use App\Runs\RunProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** Проверка HTTP-контракта и перевод ошибок регистрации. */
final class RunController
{
    /** Читаем исходный JSON без преобразования строк в числа. */
    #[OA\Post(
        path:'/api/projects/{project}/runs', summary:'@runStart', description:'@runRules',
        parameters:[
            new OA\Parameter(name:'project', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
            new OA\Parameter(name:'Idempotency-Key', in:'header', required:true, schema:new OA\Schema(type:'string', pattern:RegisterImport::KEY), example:'demo-01'),
        ],
        requestBody:new OA\RequestBody(required:true, content:new OA\JsonContent(type:'object', required:['import_id'],
            additionalProperties:false, properties:[
                new OA\Property(property:'import_id', type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX, example:1),
            ])),
        responses:[
            new OA\Response(response:202, description:'@runAccepted', content:new RunContent(),
                headers:[new OA\Header(header:'Location', description:'@runLink', schema:new OA\Schema(type:'string'))]),
            new OA\Response(response:200, description:'@runRepeat', content:new RunContent()),
            new OA\Response(response:404, description:'@runMissing'),
            new OA\Response(response:409, description:'@runConflict', content:new OA\JsonContent(type:'object', required:['code','message'], properties:[
                new OA\Property(property:'code', type:'string', enum:['idempotency_conflict','import_not_ready']),
                new OA\Property(property:'message', type:'string'),
            ])),
            new OA\Response(response:422, description:'@runInvalid'),
            new OA\Response(response:503, description:'@runUnavailable'),
        ],
    )]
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
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(),409);
        } catch (\Throwable) {
            return $this->error('run_unavailable',503);
        }
    }

    /** Не раскрываем наличие замера в другом проекте. */
    #[OA\Get(path:'/api/projects/{project}/runs/{run}', summary:'@runLink', parameters:[
        new OA\Parameter(name:'project', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
        new OA\Parameter(name:'run', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
    ], responses:[
        new OA\Response(response:200, description:'@runRepeat', content:new RunContent()),
        new OA\Response(response:404, description:'@runMissing'),
    ])]
    public function show(string $project, string $run, RunProgress $progress): JsonResponse
    {
        $data = $progress((int) $project,(int) $run);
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
