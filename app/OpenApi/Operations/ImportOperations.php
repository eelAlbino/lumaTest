<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\IdempotencyKey;
use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Accepted;
use App\OpenApi\Responses\Conflict;
use App\OpenApi\Responses\Failure;
use App\OpenApi\Schemas\ImportContent;
use OpenApi\Attributes as OA;

/** Контракт маршрутов ImportController. */
#[OA\Post(
    path:'/api/projects/{project}/imports', operationId:'da8b31ef3311bbe85299b16ab01366b9', summary:'@upload', description:'@format',
    parameters:[
        new PathId('project'),
        new IdempotencyKey(),
    ],
    requestBody:new OA\RequestBody(required:true, content:new OA\MediaType(mediaType:'multipart/form-data',
        schema:new OA\Schema(type:'object', required:['file'], additionalProperties:false, properties:[
            new OA\Property(property:'file', type:'string', format:'binary'),
        ]))),
    responses:[
        new Accepted('@accepted', new ImportContent(), '@link'),
        new Accepted('@repeat', new ImportContent(), '@link', 200),
        new Failure(404, '@missing', 'missing'),
        new Conflict('@conflict', ['idempotency_conflict']),
        new Failure(413, '@large', 'large'),
        new Failure(422, '@invalidUpload', 'invalid'),
        new Failure(503, '@storage', 'storage'),
    ],
)]
#[OA\Get(
    path:'/api/projects/{project}/imports/{import}', operationId:'00044eaee6b17c41d6af2b568c23126b', summary:'@status', description:'@importRead',
    parameters:[
        new PathId('project'),
        new PathId('import'),
    ],
    responses:[
        new OA\Response(response:200, description:'@counts', content:new ImportContent(true)),
        new Failure(404, '@missing', 'missing'),
    ],
)]
final class ImportOperations
{
}
