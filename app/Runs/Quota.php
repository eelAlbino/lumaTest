<?php

namespace App\Runs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Внешний допуск Redis и окончательная проверка по журналу PostgreSQL. */
final readonly class Quota
{
    private function __construct(public string $scope, public int $rpm, public int $rpd) {}

    /** null закрывает допуск даже при доступном ключе. */
    public static function settings(string $mode,string $provider): ?self
    {
        $q = config("runs.quotas.$provider");
        if (!is_string($q['group'] ?? null) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$q['group'])
            || !is_int($q['rpm']) || !is_int($q['rpd']) || min($q['rpm'],$q['rpd'])<1
            || max($q['rpm'],$q['rpd'])>999999999) {
            return null;
        }
        return new self("$mode:$provider:".$q['group'],$q['rpm'],$q['rpd']);
    }

    /** 0 означает допуск, положительное число — ожидание в мс, null — неопределённость. */
    public function acquire(string $token): ?int
    {
        try {
            $ms = Redis::eval(file_get_contents(resource_path('quota.lua')),1,"quota:$this->scope",
                $this->rpm,$this->rpd,$token);
            return is_int($ms) && $ms>=0 && $ms<=86400000 ? $ms : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** После блокировки группы. N-я и M-я последние записи включают незакрытые попытки. */
    public function wait(): int
    {
        return DB::scalar(<<<'SQL'
            SELECT ceil(1000*extract(epoch FROM greatest(interval '0',
                (SELECT admitted_at FROM run_attempts WHERE scope=? AND admitted_at>statement_timestamp()-interval '60 seconds'
                    ORDER BY admitted_at DESC OFFSET ? LIMIT 1)+interval '60 seconds'-statement_timestamp(),
                (SELECT admitted_at FROM run_attempts WHERE scope=? AND admitted_at>statement_timestamp()-interval '24 hours'
                    ORDER BY admitted_at DESC OFFSET ? LIMIT 1)+interval '24 hours'-statement_timestamp()
            )))::bigint
            SQL,[$this->scope,$this->rpm-1,$this->scope,$this->rpd-1]);
    }

    /** Внутри транзакции после пары. Отдельный запрос времени исключает ожидание блокировки. */
    public static function lock(string $scope): object
    {
        DB::table('quota_groups')->where('scope',$scope)->lockForUpdate()->firstOrFail();
        return DB::selectOne('SELECT blocked,ceil(1000*extract(epoch FROM paused_until-clock_timestamp()))::bigint ms
            FROM quota_groups WHERE scope=?',[$scope]);
    }
}
