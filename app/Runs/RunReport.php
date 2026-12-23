<?php

namespace App\Runs;

use Illuminate\Support\Facades\DB;

/** Один снимок для прогресса и обеих независимых выборок фактов. */
final class RunReport
{
    // Соединяем только текущую попытку. Упоминание уникально по паре и участнику.
    // Явный ID в pairs даёт планировщику статистику конкретного замера даже при материализации target.
    // Два рейтинга читают sample независимо, иначе ссылки размножили бы голоса конкурентов.
    // Для хоста сначала убираем повтор пары, чтобы сортировать только итоговые счётчики.
    // Сортировка C фиксирует порядок ключей до LIMIT независимо от локали базы.
    public const SQL = <<<'SQL'
        WITH target AS (
            SELECT r.id,r.project_id,r.import_id,r.mode,r.expected,b.id brand_id,n.display_name brand
            FROM runs r LEFT JOIN project_brands b ON b.project_id=r.project_id AND b.role='brand'
            LEFT JOIN brand_names n ON n.brand_id=b.id AND n.is_primary
            WHERE r.project_id=? AND r.id=?
        ), pairs AS (
            SELECT q.id,q.provider,q.status,q.first_reserved_at IS NOT NULL started,
                a.run_request_id IS NULL missing,a.parser_version,a.parse_error,t.actual_model,
                m.brand_id IS NOT NULL hit,r.mode='offline' OR NOT p.synthetic ranked
            FROM target r JOIN run_requests q ON q.run_id=r.id
            JOIN run_providers p ON p.run_id=r.id AND p.provider=q.provider
            LEFT JOIN answers a ON a.run_request_id=q.id AND q.status='succeeded'
            LEFT JOIN run_attempts t ON t.run_request_id=a.run_request_id AND t.attempt_no=q.attempt_no
            LEFT JOIN answer_mentions m ON m.run_request_id=a.run_request_id AND m.brand_id=r.brand_id
            WHERE q.run_id=?
        ), sample AS (
            SELECT id FROM pairs WHERE ranked AND parser_version IS NOT NULL
        ), counts AS (
            SELECT provider,bool_or(started) started,
                count(*) FILTER (WHERE status='pending') pending,
                count(*) FILTER (WHERE status IN ('reserved','in_flight')) in_progress,
                count(*) FILTER (WHERE status='succeeded') succeeded,
                count(*) FILTER (WHERE status='failed') failed,
                count(*) FILTER (WHERE status='unknown') unknown,
                count(parser_version) analyzed,
                count(*) FILTER (WHERE status='succeeded' AND missing) missing_answers,
                count(*) FILTER (WHERE parser_version IS NULL AND parse_error IS NOT NULL) parse_failed,
                count(*) FILTER (WHERE parser_version IS NOT NULL AND parse_error IS NOT NULL) reparse_failed,
                count(*) FILTER (WHERE parser_version IS NOT NULL AND hit) brand_hits
            FROM pairs GROUP BY provider
        ), competitors AS (
            SELECT b.id,n.display_name name,count(*) answers
            FROM sample s JOIN answer_mentions m ON m.run_request_id=s.id
            JOIN project_brands b ON b.id=m.brand_id AND b.role='competitor'
            JOIN brand_names n ON n.brand_id=b.id AND n.is_primary
            GROUP BY b.id,n.id ORDER BY answers DESC,n.name_key COLLATE "C",b.id LIMIT 10
        ), domains AS (
            SELECT host,count(*) answers FROM (
                SELECT DISTINCT s.id,u.host FROM sample s
                JOIN answer_sources u ON u.run_request_id=s.id
            ) unique_hosts
            GROUP BY host ORDER BY answers DESC,host COLLATE "C" LIMIT 10
        )
        SELECT r.*,p.provider,p.model,p.synthetic,c.started,c.pending,c.in_progress,c.succeeded,
            c.failed,c.unknown,c.analyzed,c.missing_answers,c.parse_failed,c.reparse_failed,c.brand_hits,
            (SELECT json_object_agg('v'||version,n ORDER BY version) FROM (
                SELECT parser_version version,count(*) n FROM pairs WHERE provider=p.provider
                AND parser_version IS NOT NULL GROUP BY parser_version
            ) v) parser_versions,
            (SELECT json_agg(x ORDER BY x.model) FROM (
                SELECT actual_model model,count(*) answers FROM pairs WHERE provider=p.provider
                AND actual_model IS NOT NULL GROUP BY actual_model
            ) x) actual_models,
            (SELECT json_agg(x) FROM competitors x) competitors,
            (SELECT json_agg(x) FROM domains x) domains
        FROM target r JOIN run_providers p ON p.run_id=r.id JOIN counts c USING (provider)
        ORDER BY p.position
        SQL;

    /** Возвращает null при несовпадении проекта и замера. В PHP попадают только агрегаты. */
    public function __invoke(int $project, int $id): ?array
    {
        $rows = DB::select(self::SQL, [$project,$id,$id]);
        if (!$rows) {
            return null;
        }
        $run = $rows[0];
        $providers = $ranked = [];
        foreach ($rows as $row) {
            $counts = (array) $row;
            $counts['expected'] = intdiv($run->expected, 2);
            $counts['parser_versions'] = json_decode($row->parser_versions ?? '{}',true,flags:JSON_THROW_ON_ERROR);
            $providers[] = self::summary([$counts]) + [
                'provider'=>$row->provider,'model'=>$row->model,'synthetic'=>$row->synthetic,
                'actual_models'=>json_decode($row->actual_models ?? '[]',true,flags:JSON_THROW_ON_ERROR),
                'brand_hits'=>$row->brand_hits,'visibility'=>self::ratio($row->brand_hits,$row->analyzed),
            ];
            if ($run->mode === 'offline' || !$row->synthetic) {
                $ranked[] = $counts;
            }
        }
        $summary = self::summary($providers);
        $scope = self::sample($ranked) + [
            'providers'=>array_column($ranked,'provider'),'synthetic'=>$run->mode === 'offline',
        ];
        return [
            'id'=>$id,'project_id'=>$project,'import_id'=>$run->import_id,'mode'=>$run->mode,
            'brand'=>['id'=>$run->brand_id,'name'=>$run->brand],
            'status'=>RunProgress::status((object) $summary, in_array(true,array_column($rows,'started'),true)),
            'summary'=>$summary,'providers'=>$providers,'ranking_scope'=>$scope,
            'top_competitors'=>self::top($run->competitors,'visibility',$scope['analyzed']),
            'top_domains'=>self::top($run->domains,'answer_share',$scope['analyzed']),
        ];
    }

    /** @param list<array> $rows Позиции из одного снимка. */
    private static function sample(array $rows): array
    {
        $expected = array_sum(array_column($rows,'expected'));
        $analyzed = array_sum(array_column($rows,'analyzed'));
        $versions = [];
        foreach ($rows as $row) {
            foreach ($row['parser_versions'] as $key=>$count) {
                $versions[$key] = ($versions[$key] ?? 0) + $count;
            }
        }
        return compact('expected','analyzed') + ['coverage'=>self::ratio($analyzed,$expected),
            'parser_versions'=>(object) $versions,'mixed_parser_versions'=>count($versions)>1];
    }

    /** Одна классификация для позиции и сводки. Пропущенный ответ входит в unparsed. */
    private static function summary(array $rows): array
    {
        $s = self::sample($rows);
        foreach (['pending','in_progress','succeeded','failed','unknown','missing_answers','parse_failed','reparse_failed'] as $key) {
            $s[$key] = array_sum(array_column($rows,$key));
        }
        $s['unparsed'] = $s['succeeded'] - $s['analyzed'] - $s['parse_failed'];
        $s['errors'] = ['total'=>$s['failed']+$s['parse_failed'],'failed'=>$s['failed'],'parse_failed'=>$s['parse_failed']];
        $s['is_partial'] = $s['pending']+$s['in_progress']+$s['unparsed']+$s['parse_failed'] > 0;
        $s['has_gaps'] = $s['analyzed'] < $s['expected'];
        return $s;
    }

    /** Сохраняем порядок PostgreSQL. @return list<array> */
    private static function top(?string $json, string $key, int $size): array
    {
        $top = json_decode($json ?? '[]',true,flags:JSON_THROW_ON_ERROR);
        foreach ($top as $i=>$item) {
            $top[$i][$key] = self::ratio($item['answers'],$size);
        }
        return $top;
    }

    /** null означает отсутствие наблюдений. */
    private static function ratio(int $count, int $size): ?float
    {
        return $size ? round($count/$size,4) : null;
    }
}
