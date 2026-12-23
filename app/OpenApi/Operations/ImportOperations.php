<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\IdempotencyKey;
use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Accepted;
use App\OpenApi\Responses\Conflict;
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
        new OA\Response(response:200, description:'@repeat', content:new ImportContent()),
        new OA\Response(response:404, description:'@missing'),
        new Conflict('@conflict', ['idempotency_conflict']),
        new OA\Response(response:413, description:'@large'),
        new OA\Response(response:422, description:'@invalidUpload'),
        new OA\Response(response:503, description:'@storage'),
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
        new OA\Response(response:404, description:'@missing'),
    ],
)]
final class ImportOperations
{
}
