<?php

namespace App\Console\Commands;

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Imports\ProcessImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/** PostgreSQL сохраняет задания даже при потере всей очереди. */
final class DispatchWork extends Command
{
    protected $signature = 'work:dispatch {--once}';

    /** Пауза ограничивает нагрузку и при недоступности зависимостей до миграций. */
    public function handle(Delivery $delivery): int
    {
        // Зависший Redis не должен останавливать восстановление на минуту.
        config([
            'database.redis.default.timeout' => 2,
            'database.redis.default.read_write_timeout' => 2,
        ]);
        do {
            try {
                $delivery->recover();
                $this->imports();
                $this->requests();
                $delay = 1;
            } catch (Throwable) {
                $this->error((require resource_path('imports.ru.php'))['dispatch']);
                $delay = 5;
            }
            if ($this->option('once')) {
                return $delay === 1 ? 0 : 1;
            }
            sleep($delay);
        } while (true);
    }

    /** Целевой запас для импорта — 20 мест. При параллельной выдаче порог мягкий. */
    private function requests(): void
    {
        $limit = min(40, 80 - Queue::size());
        if ($limit < 1) {
            return;
        }
        $rows = DB::select(<<<'SQL'
            WITH due AS (
                SELECT q.id,q.next_dispatch_at FROM run_requests q
                JOIN run_providers s ON s.run_id=q.run_id AND s.provider=q.provider
                JOIN quota_groups g ON g.scope=s.scope
                WHERE q.status='pending' AND q.next_dispatch_at<=now() AND q.not_before<=now()
                    AND g.blocked IS NULL AND (g.paused_until IS NULL OR g.paused_until<=now())
                ORDER BY q.next_dispatch_at,q.id LIMIT ? FOR UPDATE OF q SKIP LOCKED
            ), claimed AS (
                UPDATE run_requests q SET next_dispatch_at=now()+interval '75 seconds'
                FROM due WHERE q.id=due.id RETURNING q.id,q.attempt_no,due.next_dispatch_at
            )
            SELECT id,attempt_no FROM claimed ORDER BY next_dispatch_at,id
            SQL, [$limit]);
        // Между commit и push возможен сбой. По сроку снова публикуем ту же попытку.
        // Если первое сообщение всё же дошло, второй захват отсечёт Delivery::reserve.
        foreach ($rows as $row) {
            Queue::push(new ExecuteRequest($row->id,$row->attempt_no));
        }
    }

    /** Один SQL в autocommit. Потеря публикации после commit задержит работу на 75 секунд. */
    private function imports(): void
    {
        $limit = min(20, 100 - Queue::size());
        if ($limit < 1) {
            return;
        }
        $rows = DB::select(<<<'SQL'
            WITH due AS (
                SELECT id FROM prompt_imports
                WHERE status IN ('pending','processing') AND next_dispatch_at <= now()
                ORDER BY next_dispatch_at, id LIMIT ? FOR UPDATE SKIP LOCKED
            )
            UPDATE prompt_imports i SET next_dispatch_at=now()+interval '75 seconds'
            FROM due WHERE i.id=due.id RETURNING i.id
            SQL, [$limit]);
        foreach ($rows as $row) {
            Queue::push(new ProcessImport($row->id));
        }
    }
}
