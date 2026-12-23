<?php

namespace App\Runs;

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
            if (config('runs.mode') !== 'offline' || !in_array($provider, ['openai','gemini'], true)
                || !is_string($model) || !preg_match('/^[a-zA-Z0-9._-]{1,100}$/D', $model)) {
                throw new RuntimeException();
            }
            $expected = 2 * $source->imported_count;
            $id = DB::scalar(<<<'SQL'
                INSERT INTO runs(project_id,import_id,idempotency_key,mode,expected)
                VALUES (?,?,?,'offline',?) ON CONFLICT (project_id,idempotency_key) DO NOTHING RETURNING id
                SQL, [$project,$import,$key,$expected]);
            if (!$id) {
                // Отдельный SELECT видит победителя на READ COMMITTED.
                return $this->repeat($existing->first(), $import);
            }
            DB::insert(<<<'SQL'
                INSERT INTO run_providers(run_id,position,provider,model,synthetic,timeout_seconds)
                VALUES (?,1,?,?,true,30),(?,2,'stub','stub-v1',true,30)
                SQL, [$id,$provider,$model,$id]);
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
