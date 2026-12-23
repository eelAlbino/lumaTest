<?php

namespace App\Http;

use App\Imports\RegisterImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

/** Регистрация не зависит от доступности очереди. */
final class ImportController
{
    /** Отдаём ссылку на состояние только после регистрации. */
    #[OA\Post(
        path:'/api/projects/{project}/imports', summary:'@upload', description:'@format',
        parameters:[
            new OA\Parameter(name:'project', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
            new OA\Parameter(name:'Idempotency-Key', in:'header', required:true, schema:new OA\Schema(type:'string', pattern:RegisterImport::KEY), example:'demo-01'),
        ],
        requestBody:new OA\RequestBody(required:true, content:new OA\MediaType(mediaType:'multipart/form-data',
            schema:new OA\Schema(type:'object', required:['file'], additionalProperties:false, properties:[
                new OA\Property(property:'file', type:'string', format:'binary'),
            ]))),
        responses:[
            new OA\Response(response:202, description:'@accepted', content:new ImportContent(),
                headers:[new OA\Header(header:'Location', description:'@link', schema:new OA\Schema(type:'string'))]),
            new OA\Response(response:200, description:'@repeat', content:new ImportContent()),
            new OA\Response(response:404, description:'@missing'),
            new OA\Response(response:409, description:'@conflict', content:new OA\JsonContent(type:'object', required:['code','message'], properties:[
                new OA\Property(property:'code', type:'string', enum:['idempotency_conflict']),
                new OA\Property(property:'message', type:'string'),
            ])),
            new OA\Response(response:413, description:'@large'),
            new OA\Response(response:422, description:'@invalidUpload'),
            new OA\Response(response:503, description:'@storage'),
        ],
    )]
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
    #[OA\Get(
        path:'/api/projects/{project}/imports/{import}', summary:'@status',
        parameters:[
            new OA\Parameter(name:'project', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
            new OA\Parameter(name:'import', in:'path', required:true, schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX)),
        ],
        responses:[
            new OA\Response(response:200, description:'@counts', content:new ImportContent(true)),
            new OA\Response(response:404, description:'@missing'),
        ],
    )]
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
