<?php

namespace App\Runs;

use App\Providers\Provider;
use App\Providers\Result;
use App\Providers\Stub;

/** Локальный исполнитель без HTTP и внутренних повторов. */
class Offline implements Provider
{
    /** Использует только зафиксированные настройки и неизменяемый текст. */
    public function send(object $input): Result
    {
        if ($input->provider==='stub') {
            return app(Stub::class)->send($input);
        }
        return new Result(messages:[sprintf('[synthetic %s/%s] %s', $input->provider, $input->model, $input->content)]);
    }
}
