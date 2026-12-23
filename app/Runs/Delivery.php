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
            WHERE id=? AND attempt_no=? AND status='pending' AND not_before<=clock_timestamp() RETURNING owner
            SQL, [(string) Str::uuid(),$id,$no]);
    }

    /**
     * Возвращает данные одной отправки после commit либо null при ожидании, отказе или потере владения.
     * Сначала обращаемся к Redis без блокировок SQL. Затем повторно проверяем владельца под блокировкой.
     */
    public function begin(int $id, int $no, string $owner): ?object
    {
        $snapshot = DB::selectOne("SELECT r.mode,s.* FROM run_requests q JOIN runs r ON r.id=q.run_id
            JOIN run_providers s ON s.run_id=q.run_id AND s.provider=q.provider
            WHERE q.id=? AND q.owner=? AND q.attempt_no=? AND q.status='reserved' AND q.lease_until>clock_timestamp()",
            [$id,$owner,$no]);
        if (!$snapshot) {
            return null;
        }
        $quota = Quota::settings($snapshot->mode,$snapshot->provider);
        $valid = $quota?->scope===$snapshot->scope && app(Access::class)->allows($snapshot);
        $start = hrtime(true);
        // Слот Redis может пережить откат SQL. Лишнее ожидание безопаснее
        // возврата слота, когда исход commit неизвестен и вызов мог состояться.
        $ms = $valid ? $quota->acquire($owner) : null;
        return DB::transaction(function () use ($id,$no,$owner,$quota,$valid,$ms,$start) {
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
            if (!$valid || $quota->scope!==$input->scope) {
                $reason = $quota?->scope!==$input->scope ? 'quota_config' : 'execution_blocked';
                DB::update("UPDATE run_requests SET status='failed',error_code=?,
                    owner=null,lease_until=null WHERE id=? AND lease_until>clock_timestamp()",[$reason,$id]);
                return null;
            }
            if ($ms!==0) {
                return $this->defer($id,$ms===null ? 'redis_unavailable' : 'quota',$ms ?? random_int(5000,10000));
            }
            $group = Quota::lock($input->scope);
            if ($group->blocked || $group->ms>0) {
                return $this->defer($id,'group_pause',$group->blocked ? 0 : $group->ms);
            }
            if (!$input->synthetic && ($wait=$quota->wait())>0) {
                return $this->defer($id,'quota',$wait);
            }
            if (hrtime(true)-$start>1_000_000_000) {
                return $this->defer($id,'stale_slot',5000);
            }
            if (!DB::update("UPDATE run_requests SET status='in_flight',wait_reason=null,lease_until=clock_timestamp()+interval '60 seconds'
                WHERE id=? AND lease_until>clock_timestamp()",[$id])) {
                return null;
            }
            if (!$input->synthetic && !$this->charge($input->run_id,$no)) {
                DB::update("UPDATE run_requests SET status='failed',stop_reason='retry_budget_exhausted',
                    owner=null,lease_until=null WHERE id=?",[$id]);
                return null;
            }
            DB::insert('INSERT INTO run_attempts(run_request_id,attempt_no,scope) VALUES (?,?,?)', [$id,$no,$input->scope]);
            $input->deadline = $start+1_000_000_000;
            return $input;
        });
    }

    /** Под блокировкой пары. Ожидание не открывает попытку. */
    private function defer(int $id,string $reason,int $ms): null
    {
        DB::update("UPDATE run_requests SET status='pending',owner=null,lease_until=null,wait_reason=?,
            not_before=statement_timestamp()+? * interval '1 millisecond',
            next_dispatch_at=statement_timestamp()+? * interval '1 millisecond'
            WHERE id=? AND lease_until>clock_timestamp()",[$reason,$ms,$ms,$id]);
        return null;
    }

    /**
     * Порядок блокировок — пара, группа, замер, попытка.
     * Из двух позиций на строку только одна платная. Резервируем первые вызовы
     * всех строк заранее, иначе повторы в начале файла могут исчерпать весь лимит.
     */
    private function charge(int $run,int $no): bool
    {
        return (bool) DB::update($no===1
            ? 'UPDATE runs SET first_used=first_used+1 WHERE id=? AND first_used<expected/2'
            : 'UPDATE runs SET retry_used=retry_used+1 WHERE id=? AND (live_limit=0 OR retry_used<live_limit-expected/2)',[$run]);
    }

    /** Атомарно закрываем попытку и сохраняем ответ. Длительность вызова в мс. */
    public function finish(int $id, int $no, string $owner, int $ms, Result $result): void
    {
        DB::transaction(function () use ($id,$no,$owner,$ms,$result) {
            $error = $result->error;
            $outcome = match ($result->category()) {
                null=>'succeeded', 'unknown'=>'unknown', default=>'failed',
            };
            $pair = DB::selectOne("SELECT q.*,s.scope,s.synthetic FROM run_requests q
                JOIN run_providers s ON s.run_id=q.run_id AND s.provider=q.provider
                WHERE q.id=? AND q.attempt_no=? AND q.owner=? AND q.status='in_flight' FOR UPDATE OF q",[$id,$no,$owner]);
            if (!$pair) {
                return;
            }
            $policy = new Retry($error,$result->retrySeconds,$pair->rate_errors,$pair->server_errors,random_int(0,1000));
            if ($policy->again || $policy->pause || $policy->block) {
                Quota::lock($pair->scope);
            }
            $spent = $policy->again && !$pair->synthetic && DB::scalar(
                'SELECT live_limit>0 AND retry_used>=live_limit-expected/2 FROM runs WHERE id=?',[$pair->run_id]);
            $again = $policy->again && !$spent;
            $won = DB::update(<<<'SQL'
                UPDATE run_requests SET status=?,error_code=?,owner=null,lease_until=null,
                    rate_errors=rate_errors+?,server_errors=server_errors+?,attempt_no=attempt_no+?,
                    wait_reason=?,stop_reason=?,not_before=statement_timestamp()+? * interval '1 millisecond',
                    next_dispatch_at=statement_timestamp()+? * interval '1 millisecond'
                WHERE id=? AND attempt_no=? AND owner=? AND status='in_flight' AND lease_until>clock_timestamp()
                SQL, [$again ? 'pending' : $outcome,$error,(int)($error==='rate_limit'),(int)($error==='server_error'),
                    (int)$again,$again ? $error : null,$spent ? 'retry_budget_exhausted' : null,
                    $policy->delay,$policy->delay,$id,$no,$owner]);
            if (!$won) {
                return;
            }
            if ($policy->pause) {
                DB::update("UPDATE quota_groups SET paused_until=greatest(paused_until,clock_timestamp()+? * interval '1 millisecond')
                    WHERE scope=?",[$policy->pause,$pair->scope]);
            }
            if ($policy->block) {
                DB::update('UPDATE quota_groups SET blocked=? WHERE scope=?',[$policy->block,$pair->scope]);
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

    /**
     * Одна пачка в autocommit. У reserved ещё нет разрешения отправлять запрос.
     * После перехода в in_flight провайдер уже мог списать деньги. Потеря worker
     * оставляет unknown без автоматической отправки и без возврата лимита.
     */
    public function recover(): void
    {
        DB::statement(<<<'SQL'
            WITH expired AS (
                SELECT id FROM run_requests WHERE status IN ('reserved','in_flight') AND lease_until<=now()
                ORDER BY lease_until,id LIMIT 100 FOR UPDATE SKIP LOCKED
            ), recovered AS (
                UPDATE run_requests q SET owner=null,lease_until=null,next_dispatch_at=now(),
                    status=CASE WHEN status='reserved' THEN 'pending' ELSE 'unknown' END,
                    error_code=CASE WHEN status='in_flight' THEN 'lease_expired' ELSE error_code END
                FROM expired WHERE q.id=expired.id RETURNING q.id,q.attempt_no,q.status
            )
            UPDATE run_attempts a SET outcome='unknown',error_class='unknown',error_code='lease_expired',finished_at=clock_timestamp()
            FROM recovered r WHERE r.status='unknown' AND a.run_request_id=r.id AND a.attempt_no=r.attempt_no
            SQL);
    }
}
