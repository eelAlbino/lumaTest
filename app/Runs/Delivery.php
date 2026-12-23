<?php

namespace App\Runs;

use App\Providers\Access;
use App\Providers\Result;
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
                SELECT p.content,p.line_number,r.project_id,r.mode,s.*
                FROM run_requests q JOIN runs r ON r.id=q.run_id JOIN prompts p ON p.id=q.prompt_id
                JOIN run_providers s ON s.run_id=q.run_id AND s.provider=q.provider
                WHERE q.id=? AND q.attempt_no=? AND q.owner=? AND q.status='reserved'
                    AND q.lease_until>clock_timestamp() FOR UPDATE OF q
                SQL, [$id,$no,$owner]);
            if (!$input) {
                return null;
            }
            if (!app(Access::class)->allows($input)) {
                DB::update("UPDATE run_requests SET status='failed',error_code='execution_blocked',
                    owner=null,lease_until=null WHERE id=? AND lease_until>clock_timestamp()",[$id]);
                return null;
            }
            if (!DB::update("UPDATE run_requests SET status='in_flight',lease_until=clock_timestamp()+interval '60 seconds'
                WHERE id=? AND lease_until>clock_timestamp()",[$id])) {
                return null;
            }
            DB::insert('INSERT INTO run_attempts(run_request_id,attempt_no) VALUES (?,?)', [$id,$no]);
            return $input;
        });
    }

    /** Атомарно закрываем попытку и сохраняем ответ. Длительность вызова в мс. */
    public function finish(int $id, int $no, string $owner, int $ms, Result $result): void
    {
        DB::transaction(function () use ($id,$no,$owner,$ms,$result) {
            $error = $result->error;
            $outcome = match ($result->category()) {
                null=>'succeeded', 'unknown'=>'unknown', default=>'failed',
            };
            $won = DB::update(<<<'SQL'
                UPDATE run_requests SET status=?,error_code=?,owner=null,lease_until=null
                WHERE id=? AND attempt_no=? AND owner=? AND status='in_flight' AND lease_until>clock_timestamp()
                SQL, [$outcome,$error,$id,$no,$owner]);
            if (!$won) {
                return;
            }
            DB::table('run_attempts')->where('run_request_id',$id)->where('attempt_no',$no)->update([
                'outcome'=>$outcome, 'finished_at'=>DB::raw('clock_timestamp()'), 'duration_ms'=>$ms,
                'error_code'=>$error, 'error_class'=>$result->category(), 'http_status'=>$result->status,
                'request_id'=>$result->requestId, 'response_id'=>$result->responseId, 'actual_model'=>$result->model,
                'retry_after_seconds'=>$result->retrySeconds,
                'usage'=>$result->usage===null ? null : json_encode($result->usage,JSON_THROW_ON_ERROR),
            ]);
            if ($outcome==='succeeded') {
                DB::insert(<<<'SQL'
                    INSERT INTO answers(run_request_id,content,synthetic,messages,sources)
                    SELECT q.id,?,s.synthetic,?,? FROM run_requests q
                    JOIN run_providers s ON s.run_id=q.run_id AND s.provider=q.provider WHERE q.id=?
                    SQL, [$result->messages ? implode("\n",$result->messages) : null,
                        json_encode($result->messages,JSON_THROW_ON_ERROR),json_encode($result->sources,JSON_THROW_ON_ERROR),$id]);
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
            UPDATE run_attempts a SET outcome='unknown',error_class='unknown',error_code='lease_expired',finished_at=clock_timestamp()
            FROM recovered r WHERE r.status='unknown' AND a.run_request_id=r.id AND a.attempt_no=r.attempt_no
            SQL);
    }
}
