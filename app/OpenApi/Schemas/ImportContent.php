<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Регистрация и состояние имеют общее ядро. */
final class ImportContent extends OA\JsonContent
{
    /** В GET включаем только зафиксированные счётчики. */
    public function __construct(bool $progress = false)
    {
        $fields = [
            new OA\Property(property:'id', type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX),
            new OA\Property(property:'project_id', type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX),
            new OA\Property(property:'status', type:'string', enum:['pending','processing','ready','failed']),
        ];
        if ($progress) {
            $fields[] = new OA\Property(property:'imported_count', type:'integer', minimum:0);
            $fields[] = new OA\Property(property:'skipped_count', type:'integer', minimum:0);
            $fields[] = new OA\Property(property:'error', type:'object', nullable:true,
                required:['code','line','message'], additionalProperties:false, properties:[
                    new OA\Property(property:'code', type:'string', enum:['empty','too_long','encoding','nul','bom','separator','storage']),
                    new OA\Property(property:'line', type:'integer', minimum:1, nullable:true),
                    new OA\Property(property:'message', type:'string'),
                ]);
        } else {
            $fields[] = new OA\Property(property:'status_url', type:'string');
        }
        parent::__construct(type:'object', required:['data'], additionalProperties:false, properties:[
            new OA\Property(property:'data', type:'object', required:array_column($fields,'property'),
                properties:$fields, additionalProperties:false),
        ], example:$progress ? '@progress' : '@registered');
    }
}
