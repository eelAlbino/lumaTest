<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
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
            $failure = match ($probe->run()) {
                0 => null,
                2 => 'dependency',
                default => 'unexpected',
            };
        } catch (ProcessTimedOutException) {
            $failure = 'timeout';
        } catch (RuntimeException) {
            $failure = 'process';
        }

        if ($failure !== null) {
            $messages = require resource_path('diagnostics.ru.php');
            Log::warning($messages[$failure], [
                'readiness' => $failure,
                'stage' => $probe->isStarted() ? $this->lastStage($probe->getOutput()) : 'unknown',
            ]);
        }

        $ready = $failure === null;

        return response()->json(['ready' => $ready], $ready ? 200 : 503);
    }

    /** Берём последнюю метку процесса. Сырые stdout и stderr в журнал не передаём. */
    private function lastStage(string $output): string
    {
        $lines = explode("\n", trim($output));
        $stage = end($lines);

        return in_array($stage, ['postgres', 'redis'], true) ? $stage : 'unknown';
    }
}
