<?php

namespace App\Http;

use OpenApi\Attributes as OA;
use Illuminate\Http\JsonResponse;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/** Готовность зависимостей API без раскрытия параметров подключения. */
#[OA\Info(version: '1.0.0', title: '@title')]
#[OA\Get(
    path: '/api/ready',
    summary: '@summary',
    description: '@description',
    responses: [
        new OA\Response(response: 200, description: '@available', content: new ReadyContent(true)),
        new OA\Response(response: 503, description: '@unavailable', content: new ReadyContent(false)),
    ],
)]
final class ReadyController
{
    /** Общий предел в секундах покрывает и зависание DNS, и чтение из сокета. */
    public function __invoke(): JsonResponse
    {
        $probe = new Process([PHP_BINARY, base_path('tools/probe.php')]);
        $probe->setTimeout(4);

        try {
            $ready = $probe->run() === 0;
        } catch (RuntimeException) {
            $ready = false;
        }

        return response()->json(['ready' => $ready], $ready ? 200 : 503);
    }
}
