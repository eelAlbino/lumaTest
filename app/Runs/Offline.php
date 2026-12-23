<?php

namespace App\Runs;

/** Детерминированный локальный исполнитель без HTTP и внутренних повторов. */
class Offline
{
    /** Использует только зафиксированные настройки и неизменяемый текст. */
    public function send(object $input): string
    {
        return sprintf('[synthetic %s/%s] %s', $input->provider, $input->model, $input->content);
    }
}
