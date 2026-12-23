<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Снятие только ручной блокировки. История допусков и пауза остаются. */
final class QuotaStatus extends Command
{
    protected $signature = 'quota:status {--unlock=} {--reason=}';

    /** Причину фиксируем для последней операции, без вывода параметров доступа. */
    public function handle(): int
    {
        $messages = require resource_path('runs.ru.php');
        if (($scope=$this->option('unlock'))!==null) {
            $reason = trim((string)$this->option('reason'));
            if ($reason==='' || !DB::update('UPDATE quota_groups SET blocked=null,unlocked_at=now(),unlock_reason=?
                WHERE scope=? AND blocked IS NOT NULL',[$reason,$scope])) {
                $this->error($messages['unlock']);
                return 1;
            }
            $this->info($messages['unlocked']);
        }
        $this->table(['scope','blocked','paused_until','unlocked_at'],DB::table('quota_groups')
            ->get(['scope','blocked','paused_until','unlocked_at'])->map(fn($row)=>(array)$row)->all());
        return 0;
    }
}
