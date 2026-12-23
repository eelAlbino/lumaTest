<?php

namespace App\Console\Commands;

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
    public function handle(): int
    {
        // Зависший Redis не должен останавливать восстановление на минуту.
        config([
            'database.redis.default.timeout' => 2,
            'database.redis.default.read_write_timeout' => 2,
        ]);
        do {
            try {
                $this->imports();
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
