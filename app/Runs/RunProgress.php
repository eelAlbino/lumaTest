<?php

namespace App\Runs;

use Illuminate\Support\Facades\DB;

/** Сводка и позиции берутся из одного снимка PostgreSQL. */
final class RunProgress
{
    /** Один набор счётчиков для списка и подробного состояния. */
    private const COUNTS = <<<'SQL'
        bool_or(q.first_reserved_at IS NOT NULL) started,
        count(*) FILTER (WHERE q.status='pending') pending,
        count(*) FILTER (WHERE q.status IN ('reserved','in_flight')) in_progress,
        count(*) FILTER (WHERE q.status='succeeded') succeeded,
        count(*) FILTER (WHERE q.status='failed') failed,
        count(*) FILTER (WHERE q.status='unknown') unknown
        SQL;

    /**
     * Сначала ограничиваем замеры. Для дополнительного ID достаточно знать о его наличии.
     * @return list<object> Последний элемент за границей страницы служит только для has_more.
     */
    public function page(int $project, int $offset, int $limit): array
    {
        $counts = self::COUNTS;
        $rows = DB::select(<<<SQL
            WITH candidates AS (
                SELECT id,project_id,import_id,mode,expected FROM runs
                WHERE project_id=? ORDER BY id DESC LIMIT ? OFFSET ?
            ), page AS (
                SELECT *,row_number() OVER (ORDER BY id DESC) position FROM candidates
            )
            SELECT r.id,r.project_id,r.import_id,r.mode,r.expected,c.*
            FROM page r CROSS JOIN LATERAL (
                SELECT $counts FROM run_requests q WHERE q.run_id=r.id AND r.position < ?
            ) c ORDER BY r.id DESC
            SQL, [$project,$limit,$offset,$limit]);
        foreach ($rows as $index=>$row) {
            if ($index < $limit - 1) {
                $this->describe($row);
            }
        }
        return $rows;
    }

    /** Возвращает поля публичного контракта или null для отсутствующего и чужого ID. */
    public function __invoke(int $project, int $id): ?array
    {
        // Учитываем и неуспешные внешние попытки. Сумма известных токенов при
        // incomplete > 0 неполная, отсутствие данных нельзя считать нулевой стоимостью.
        $counts = self::COUNTS;
        $row = DB::selectOne(<<<SQL
            SELECT r.id,r.project_id,r.import_id,r.mode,r.expected,r.live_limit,r.first_used,r.retry_used,
                CASE WHEN r.live_limit>0 THEN r.live_limit-r.expected/2-r.retry_used END retry_remaining,
                (SELECT json_build_object('attempts',count(*),'incomplete',count(*) FILTER
                    (WHERE tokens.input IS NULL OR tokens.output IS NULL OR tokens.total IS NULL),
                    'input',sum(tokens.input),'output',sum(tokens.output),'total',sum(tokens.total))
                 FROM (
                    SELECT coalesce(usage->>'input_tokens',usage->>'promptTokenCount')::bigint input,
                        coalesce(usage->>'output_tokens',usage->>'candidatesTokenCount')::bigint output,
                        coalesce(usage->>'total_tokens',usage->>'totalTokenCount')::bigint total
                    FROM run_requests x JOIN run_attempts a ON a.run_request_id=x.id
                    WHERE x.run_id=r.id AND r.mode='live' AND x.provider<>'stub'
                 ) tokens) usage,
                (SELECT coalesce(json_agg(w ORDER BY reason),'[]') FROM (
                    SELECT reason,count(*) AS count,min(due) AS next_check,bool_or(manual) AS manual FROM (
                        SELECT coalesce(g.blocked,CASE WHEN g.paused_until>now() THEN 'group_pause' END,
                            CASE WHEN x.not_before>now() THEN x.wait_reason END,'queue') reason,
                            g.blocked IS NOT NULL manual,
                            CASE WHEN g.blocked IS NULL THEN greatest(x.not_before,g.paused_until,x.next_dispatch_at) END due
                        FROM run_requests x JOIN run_providers s ON s.run_id=x.run_id AND s.provider=x.provider
                        JOIN quota_groups g ON g.scope=s.scope WHERE x.run_id=r.id AND x.status='pending'
                    ) delays GROUP BY reason
                ) w) waits,
                (SELECT json_agg(json_build_object('provider',provider,'model',model,'synthetic',synthetic)
                    ORDER BY position) FROM run_providers WHERE run_id=r.id) providers,
                $counts
            FROM runs r JOIN run_requests q ON q.run_id=r.id
            WHERE r.project_id=? AND r.id=? GROUP BY r.id
            SQL, [$project,$id]);
        if (!$row) {
            return null;
        }
        $this->describe($row);
        $row->waits = json_decode($row->waits,true,flags:JSON_THROW_ON_ERROR);
        $row->usage = json_decode($row->usage,true,flags:JSON_THROW_ON_ERROR);
        $row->providers = json_decode($row->providers, true, flags: JSON_THROW_ON_ERROR);
        return (array) $row;
    }

    /** Заменяем внутренний признак старта публичным статусом и добавляем ссылки. */
    private function describe(object $row): void
    {
        $row->status = self::status($row, $row->started);
        unset($row->started);
        $row->status_url = "/api/projects/$row->project_id/runs/$row->id";
        $row->report_url = $row->status_url.'/report';
    }

    /** Общий статус исполнения не зависит от полноты разбора. */
    public static function status(object $row, bool $started): string
    {
        return match (true) {
            !$started => 'queued',
            $row->pending + $row->in_progress > 0 => 'running',
            $row->succeeded === $row->expected => 'completed',
            default => 'completed_with_errors',
        };
    }
}
