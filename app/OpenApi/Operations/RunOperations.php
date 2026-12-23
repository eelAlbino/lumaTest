<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\IdempotencyKey;
use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Accepted;
use App\OpenApi\Responses\Conflict;
use App\OpenApi\Responses\Failure;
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
        new Accepted('@runAccepted', new RunContent(), '@runLocation'),
        new Accepted('@runRepeat', new RunContent(), '@runLocation', 200),
        new Failure(404, '@runMissing', 'missing'),
        new Conflict('@runConflict', ['idempotency_conflict','import_not_ready']),
        new OA\Response(response:422, description:'@runInvalid',content:new OA\JsonContent(
            oneOf:[
                new OA\Schema(type:'object',required:['code','message','errors'],additionalProperties:false,properties:[
                    new OA\Property(property:'code',type:'string',enum:['invalid']),
                    new OA\Property(property:'message',type:'string'),
                    // При единственном лишнем ключе «0» PHP кодирует словарь как массив.
                    new OA\Property(property:'errors',oneOf:[
                        new OA\Schema(type:'object',minProperties:1,maxProperties:1,
                            additionalProperties:new OA\AdditionalProperties(type:'array',minItems:1,maxItems:1,
                                items:new OA\Items(type:'string'))),
                        new OA\Schema(type:'array',minItems:1,maxItems:1,
                            items:new OA\Items(type:'array',minItems:1,maxItems:1,items:new OA\Items(type:'string'))),
                    ]),
                ]),
                new OA\Schema(type:'object',required:['code','message','required','limit'],additionalProperties:false,
                    properties:[
                        new OA\Property(property:'code',type:'string',enum:['live_request_limit_exceeded']),
                        new OA\Property(property:'message',type:'string'),
                        new OA\Property(property:'required',type:'integer',minimum:1),
                        new OA\Property(property:'limit',type:'integer',minimum:1),
                    ],example:'@limitExample'),
            ],example:'@runInvalidExample')),
        new OA\Response(response:503, description:'@runUnavailable',content:new OA\JsonContent(
            type:'object',required:['code','message'],additionalProperties:false,properties:[
                new OA\Property(property:'code',type:'string',enum:['quota_config','run_unavailable']),
                new OA\Property(property:'message',type:'string'),
            ],example:'@runUnavailableExample')),
    ],
)]
#[OA\Get(path:'/api/projects/{project}/runs/{run}', operationId:'d269259a8218d612d8fd076064babab2', summary:'@runLink', description:'@runRead', parameters:[
    new PathId('project'),
    new PathId('run'),
], responses:[
    new OA\Response(response:200, description:'@runRepeat', content:new RunContent()),
    new Failure(404, '@runMissing', 'missing'),
])]
#[OA\Get(path:'/api/projects/{project}/runs/{run}/report', operationId:'runReport',
    summary:'@reportTitle', description:'@reportRules', parameters:[new PathId('project'),new PathId('run')],
    responses:[
        new OA\Response(response:200,description:'@reportTitle',content:new \App\OpenApi\Schemas\ReportContent()),
        new Failure(404,'@runMissing','missing'),
    ])]
final class RunOperations
{
}
