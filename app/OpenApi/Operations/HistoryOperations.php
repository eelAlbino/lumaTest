<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Parameters\PathId;
use App\OpenApi\Responses\Failure;
use App\OpenApi\Responses\PageError;
use App\OpenApi\Schemas\HistoryPage;
use OpenApi\Attributes as OA;

/** Обе коллекции доступны рядом с регистрацией по тому же пути. */
#[OA\Get(
    path:'/api/projects/{project}/imports', operationId:'listImports', summary:'@listImports', description:'@importsHistory',
    parameters:[
        new PathId('project'),
        new OA\Parameter(name:'page', in:'query', schema:new OA\Schema(type:'integer', minimum:1, maximum:2147483647, default:1)),
        new OA\Parameter(name:'per_page', in:'query', schema:new OA\Schema(type:'integer', minimum:1, maximum:100, default:20)),
    ],
    responses:[
        new OA\Response(response:200, description:'@pageResult', content:new HistoryPage('imports')),
        new Failure(404, '@projectMissing', 'missing'),
        new PageError(),
    ],
)]
#[OA\Get(
    path:'/api/projects/{project}/runs', operationId:'listRuns', summary:'@listRuns', description:'@runsHistory',
    parameters:[
        new PathId('project'),
        new OA\Parameter(name:'page', in:'query', schema:new OA\Schema(type:'integer', minimum:1, maximum:2147483647, default:1)),
        new OA\Parameter(name:'per_page', in:'query', schema:new OA\Schema(type:'integer', minimum:1, maximum:100, default:20)),
    ],
    responses:[
        new OA\Response(response:200, description:'@pageResult', content:new HistoryPage('runs')),
        new Failure(404, '@projectMissing', 'missing'),
        new PageError(),
    ],
)]
final class HistoryOperations
{
}
