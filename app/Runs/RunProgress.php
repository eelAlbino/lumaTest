<?php

namespace App\Runs;

use Illuminate\Support\Facades\DB;

/** Сводка и позиции берутся из одного снимка PostgreSQL. */
final class RunProgress
{
    /** Возвращает поля публичного контракта или null для отсутствующего и чужого ID. */
    public function __invoke(int $project, int $id): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT r.id,r.project_id,r.import_id,r.mode,r.expected,
                (SELECT json_agg(json_build_object('provider',provider,'model',model,'synthetic',synthetic)
                    ORDER BY position) FROM run_providers WHERE run_id=r.id) providers,
                bool_or(q.first_reserved_at IS NOT NULL) started,
                count(*) FILTER (WHERE q.status='pending') pending,
                count(*) FILTER (WHERE q.status IN ('reserved','in_flight')) in_progress,
                count(*) FILTER (WHERE q.status='succeeded') succeeded,
                count(*) FILTER (WHERE q.status='failed') failed,
                count(*) FILTER (WHERE q.status='unknown') unknown
            FROM runs r JOIN run_requests q ON q.run_id=r.id
            WHERE r.project_id=? AND r.id=? GROUP BY r.id
            SQL, [$project,$id]);
        if (!$row) {
            return null;
        }
        $row->status = match (true) {
            !$row->started => 'queued',
            $row->pending + $row->in_progress > 0 => 'running',
            $row->succeeded === $row->expected => 'completed',
            default => 'completed_with_errors',
        };
        unset($row->started);
        $row->providers = json_decode($row->providers, true, flags: JSON_THROW_ON_ERROR);
        $row->status_url = "/api/projects/$project/runs/$id";
        return (array) $row;
    }
}
