<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Только публичная сводка, все её поля обязательны. */
final class HistoryPage extends OA\JsonContent
{
    /** @param 'imports'|'runs' $collection */
    public function __construct(string $collection)
    {
        $runs = $collection === 'runs';
        $fields = [
            new OA\Property(property:'status_url', type:'string'),
            new OA\Property(property:'status', type:'string', enum:$runs
                ? ['queued','running','completed','completed_with_errors'] : ['pending','processing','ready','failed']),
        ];
        if ($runs) {
            $fields[] = new OA\Property(property:'mode', type:'string', enum:['offline','live']);
            $fields[] = new OA\Property(property:'report_url', type:'string');
        }
        foreach ($runs ? ['id','project_id','import_id'] : ['id','project_id'] as $key) {
            $fields[] = new OA\Property(property:$key, type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX);
        }
        $counts = $runs ? ['expected','pending','in_progress','succeeded','failed','unknown'] : ['imported_count','skipped_count'];
        foreach ($counts as $key) {
            $fields[] = new OA\Property(property:$key, type:'integer', minimum:0);
        }
        parent::__construct(type:'object', required:['data','meta'], additionalProperties:false, properties:[
            new OA\Property(property:'data', type:'array', maxItems:100,
                items:new OA\Items(type:'object', required:array_column($fields,'property'), properties:$fields, additionalProperties:false)),
            new OA\Property(property:'meta', type:'object', required:['page','per_page','has_more'],
                additionalProperties:false, properties:[
                    new OA\Property(property:'page', type:'integer', minimum:1, maximum:2147483647),
                    new OA\Property(property:'per_page', type:'integer', minimum:1, maximum:100),
                    new OA\Property(property:'has_more', type:'boolean'),
                ]),
        ], example:'@'.$collection.'Page');
    }
}
