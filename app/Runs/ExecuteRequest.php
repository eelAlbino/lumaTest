<?php

namespace App\Runs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/** Доставка содержит только ID пары и ожидаемый номер попытки. */
final class ExecuteRequest implements ShouldQueue
{
    public function __construct(public int $id, public int $no) {}

    /** Сбой записи после вызова оставляет in_flight для восстановления без повтора. */
    public function handle(Delivery $delivery, Offline $executor): void
    {
        $owner = $delivery->reserve($this->id,$this->no);
        if (!$owner || !($input = $delivery->begin($this->id,$this->no,$owner))) {
            return;
        }
        $start = hrtime(true);
        $answer = null;
        $outcome = 'failed';
        if (config('runs.mode') === 'offline' && $input->mode === 'offline' && $input->synthetic) {
            try {
                $answer = $executor->send($input);
                $outcome = 'succeeded';
            } catch (Throwable) {
                $outcome = 'unknown';
            }
        }
        $ms = intdiv(hrtime(true)-$start,1_000_000);
        if ($ms >= $input->timeout_seconds * 1000) {
            $outcome = 'unknown';
        }
        try {
            $delivery->finish($this->id,$this->no,$owner,$outcome,$ms,$answer);
        } catch (Throwable) {
            // QueryException может включать текст ответа в параметры SQL.
            throw new \RuntimeException((require resource_path('runs.ru.php'))['save_failed']);
        }
    }
}
