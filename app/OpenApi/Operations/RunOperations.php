<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\IdempotencyKey;
use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Accepted;
use App\OpenApi\Responses\Conflict;
use App\OpenApi\Schemas\RunContent;
use OpenApi\Attributes as OA;

/** Контракт маршрутов RunController. */
#[OA\Post(
    path:'/api/projects/{project}/runs', operationId:'673492c7605ba246cea66005e0ad0d16', summary:'@runStart', description:'@runRules',
    parameters:[
        new PathId('project'),
        new IdempotencyKey(),
    ],
    requestBody:new OA\RequestBody(required:true, content:new OA\JsonContent(type:'object', required:['import_id'],
        additionalProperties:false, properties:[
            new OA\Property(property:'import_id', type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX, example:1),
        ])),
    responses:[
        new Accepted('@runAccepted', new RunContent(), '@runLink'),
        new OA\Response(response:200, description:'@runRepeat', content:new RunContent()),
        new OA\Response(response:404, description:'@runMissing'),
        new Conflict('@runConflict', ['idempotency_conflict','import_not_ready']),
        new OA\Response(response:422, description:'@runInvalid'),
        new OA\Response(response:503, description:'@runUnavailable'),
    ],
)]
#[OA\Get(path:'/api/projects/{project}/runs/{run}', operationId:'d269259a8218d612d8fd076064babab2', summary:'@runLink', description:'@runRead', parameters:[
    new PathId('project'),
    new PathId('run'),
], responses:[
    new OA\Response(response:200, description:'@runRepeat', content:new RunContent()),
    new OA\Response(response:404, description:'@runMissing'),
])]
final class RunOperations
{
}
