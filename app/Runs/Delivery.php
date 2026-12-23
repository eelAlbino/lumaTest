<?php

namespace App\Runs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Право на отправку и фиксацию результата определяется строкой пары в PostgreSQL. */
class Delivery
{
    /** Возвращает токен на 15 секунд либо null для дубля или старой попытки. */
    public function reserve(int $id, int $no): ?string
    {
        return DB::scalar(<<<'SQL'
            UPDATE run_requests SET status='reserved',owner=?,lease_until=clock_timestamp()+interval '15 seconds',
                first_reserved_at=coalesce(first_reserved_at,clock_timestamp())
            WHERE id=? AND attempt_no=? AND status='pending' RETURNING owner
            SQL, [(string) Str::uuid(),$id,$no]);
    }

    /** Только после commit разрешён один вызов. Null означает утрату права на него. */
    public function begin(int $id, int $no, string $owner): ?object
    {
        return DB::transaction(function () use ($id,$no,$owner) {
            $input = DB::selectOne(<<<'SQL'
                UPDATE run_requests q SET status='in_flight',lease_until=clock_timestamp()+interval '60 seconds'
                FROM run_providers s, prompts p, runs r
                WHERE q.id=? AND q.attempt_no=? AND q.owner=? AND q.status='reserved'
                    AND q.lease_until>clock_timestamp() AND p.id=q.prompt_id AND r.id=q.run_id
                    AND s.run_id=q.run_id AND s.provider=q.provider
                RETURNING p.content,r.mode,s.provider,s.model,s.synthetic,s.timeout_seconds
                SQL, [$id,$no,$owner]);
            if ($input) {
                DB::insert('INSERT INTO run_attempts(run_request_id,attempt_no) VALUES (?,?)', [$id,$no]);
            }
            return $input;
        });
    }

    /** Атомарно закрываем попытку и сохраняем ответ. Длительность вызова в мс. */
    public function finish(int $id, int $no, string $owner, string $outcome, int $ms, ?string $answer = null): void
    {
        DB::transaction(function () use ($id,$no,$owner,$outcome,$ms,$answer) {
            $error = match ($outcome) {
                'succeeded'=>null,
                'failed'=>'execution_blocked',
                'unknown'=>'uncertain_result',
            };
            $won = DB::update(<<<'SQL'
                UPDATE run_requests SET status=?,error_code=?,owner=null,lease_until=null
                WHERE id=? AND attempt_no=? AND owner=? AND status='in_flight' AND lease_until>clock_timestamp()
                SQL, [$outcome,$error,$id,$no,$owner]);
            if (!$won) {
                return;
            }
            DB::update(<<<'SQL'
                UPDATE run_attempts SET outcome=?,finished_at=clock_timestamp(),duration_ms=?
                WHERE run_request_id=? AND attempt_no=?
                SQL, [$outcome,$ms,$id,$no]);
            if ($outcome === 'succeeded') {
                DB::insert('INSERT INTO answers(run_request_id,content,synthetic) VALUES (?,?,true)', [$id,$answer]);
            }
        });
    }

    /** Одна ограниченная пачка в autocommit. Только до открытия попытки возврат безопасен. */
    public function recover(): void
    {
        DB::statement(<<<'SQL'
            WITH expired AS (
                SELECT id FROM run_requests WHERE status IN ('reserved','in_flight') AND lease_until<=now()
                ORDER BY lease_until,id LIMIT 100 FOR UPDATE SKIP LOCKED
            ), recovered AS (
                UPDATE run_requests q SET owner=null,lease_until=null,next_dispatch_at=now(),
                    status=CASE WHEN status='reserved' THEN 'pending' ELSE 'unknown' END,
                    error_code=CASE WHEN status='in_flight' THEN 'lease_expired' END
                FROM expired WHERE q.id=expired.id RETURNING q.id,q.attempt_no,q.status
            )
            UPDATE run_attempts a SET outcome='unknown',finished_at=clock_timestamp()
            FROM recovered r WHERE r.status='unknown' AND a.run_request_id=r.id AND a.attempt_no=r.attempt_no
            SQL);
    }
}
