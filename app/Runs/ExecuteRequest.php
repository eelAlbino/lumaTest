<?php

namespace App\Runs;

use App\Providers\Gemini;
use App\Providers\OpenAI;
use App\Providers\Result;
use App\Providers\Stub;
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
        try {
            $adapter = $input->mode==='offline' ? $executor : match ($input->provider) {
                'stub'=>app(Stub::class), 'openai'=>new OpenAI(), 'gemini'=>new Gemini(),
            };
            // После медленного commit не используем старое разрешение.
            $result = hrtime(true)<=$input->deadline ? $adapter->send($input) : new Result('uncertain_result');
        } catch (Throwable) {
            $result = new Result('uncertain_result');
        }
        $ms = intdiv(hrtime(true)-$start,1_000_000);
        if ($ms >= $input->timeout_seconds * 1000) {
            $result->fail('timeout');
        }
        try {
            $delivery->finish($this->id,$this->no,$owner,$ms,$result);
        } catch (Throwable) {
            // QueryException может включать текст ответа в параметры SQL.
            throw new \RuntimeException((require resource_path('runs.ru.php'))['save_failed']);
        }
        if ($result->error === null) {
            app(\App\Parser\ParseAnswer::class)->afterCommit($this->id);
        }
    }
}
