<?php

namespace App\OpenApi\Operations;

use App\OpenApi\Schemas\ReadyContent;
use OpenApi\Attributes as OA;

/** Контракт маршрутов ReadyController. */
#[OA\Get(
    path: '/api/ready', operationId:'1d80c9e5ea7025112be1bf91cfded7d6',
    summary: '@summary',
    description: '@description',
    responses: [
        new OA\Response(response: 200, description: '@available', content: new ReadyContent(true)),
        new OA\Response(response: 503, description: '@unavailable', content: new ReadyContent(false)),
    ],
)]
final class ReadyOperations
{
}
