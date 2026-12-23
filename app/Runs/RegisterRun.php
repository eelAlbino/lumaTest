<?php

namespace App\Runs;

use App\Providers\Access;
use DomainException;
use Illuminate\Support\Facades\DB;
use OutOfBoundsException;
use RuntimeException;

/** Владелец транзакции регистрации. Redis в ней не участвует. */
final class RegisterRun
{
    /** @return array{int,bool} ID и признак нового запуска. */
    public function __invoke(int $project, int $import, string $key): array
    {
        return DB::transaction(function () use ($project, $import, $key) {
            $source = DB::table('prompt_imports')->where('project_id',$project)->find($import);
            if (!$source) {
                throw new OutOfBoundsException();
            }
            $existing = DB::table('runs')->where('project_id',$project)->where('idempotency_key',$key);
            if ($run = $existing->first()) {
                return $this->repeat($run, $import);
            }
            if ($source->status !== 'ready') {
                throw new DomainException('import_not_ready');
            }
            $provider = config('runs.provider');
            $model = config('runs.model');
            $mode = config('runs.mode');
            $snapshot = [
                'mode'=>$mode, 'provider'=>$provider, 'model'=>$model, 'synthetic'=>$mode==='offline',
                'connect_seconds'=>config('runs.connect_seconds'), 'timeout_seconds'=>config('runs.timeout_seconds'),
                'max_tokens'=>config('runs.max_tokens'), 'stub_mode'=>config('runs.stub_mode'),
            ];
            if ($provider==='stub' || !app(Access::class)->allows((object)$snapshot)) {
                throw new RuntimeException();
            }
            $limit = $mode==='live' ? config('runs.limit') : 0;
            $primary = Quota::settings($mode,$provider);
            $stub = Quota::settings($mode,'stub');
            if (!$primary || !$stub || !is_int($limit) || $limit<0 || $limit>999999999) {
                throw new \UnexpectedValueException('quota_config');
            }
            if ($limit && $limit<$source->imported_count) {
                throw new LimitExceeded($source->imported_count,$limit);
            }
            $expected = 2 * $source->imported_count;
            $id = DB::scalar(<<<'SQL'
                INSERT INTO runs(project_id,import_id,idempotency_key,mode,expected,live_limit)
                VALUES (?,?,?,?,?,?) ON CONFLICT (project_id,idempotency_key) DO NOTHING RETURNING id
                SQL, [$project,$import,$key,$mode,$expected,$limit]);
            if (!$id) {
                // Отдельный SELECT видит победителя на READ COMMITTED.
                return $this->repeat($existing->first(), $import);
            }
            unset($snapshot['mode']);
            $snapshot['run_id'] = $id;
            DB::table('quota_groups')->insertOrIgnore([['scope'=>$primary->scope],['scope'=>$stub->scope]]);
            DB::table('run_providers')->insert([
                ['position'=>1,'scope'=>$primary->scope]+$snapshot,
                ['position'=>2,'scope'=>$stub->scope,'provider'=>'stub','model'=>'stub-v1','synthetic'=>true]+$snapshot,
            ]);
            // Соседние ID чередуют позиции даже для больших наборов.
            $count = DB::affectingStatement(<<<'SQL'
                INSERT INTO run_requests(run_id,import_id,prompt_id,provider)
                SELECT s.run_id,p.import_id,p.id,s.provider
                FROM prompts p CROSS JOIN run_providers s
                WHERE p.import_id=? AND s.run_id=? ORDER BY p.id,s.position
                SQL, [$import,$id]);
            if ($count !== $expected) {
                throw new RuntimeException();
            }
            return [$id,true];
        });
    }

    /** @return array{int,false} Проверяем одинаково при повторе и проигранной гонке. */
    private function repeat(object $run, int $import): array
    {
        if ($run->import_id !== $import) {
            throw new DomainException('idempotency_conflict');
        }
        return [$run->id,false];
    }
}
