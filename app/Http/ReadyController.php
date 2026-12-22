<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/** Готовность зависимостей API без раскрытия параметров подключения. */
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
