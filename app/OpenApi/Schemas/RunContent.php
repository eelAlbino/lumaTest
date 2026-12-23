<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Первый ответ и оба способа чтения имеют одинаковую форму. */
final class RunContent extends OA\JsonContent
{
    /** Все счётчики обязательны даже до первой доставки. */
    public function __construct()
    {
        $fields = [
            new OA\Property(property:'mode', type:'string', enum:['offline']),
            new OA\Property(property:'status_url', type:'string'),
            new OA\Property(property:'status', type:'string', enum:['queued','running','completed','completed_with_errors']),
            new OA\Property(property:'providers', type:'array', minItems:2, maxItems:2,
                items:new OA\Items(type:'object', required:['provider','model','synthetic'], additionalProperties:false, properties:[
                    new OA\Property(property:'provider', type:'string', enum:['openai','gemini','stub']),
                    new OA\Property(property:'model', type:'string'),
                    new OA\Property(property:'synthetic', type:'boolean', enum:[true]),
                ])),
        ];
        foreach (['id','project_id','import_id'] as $name) {
            $fields[] = new OA\Property(property:$name, type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX);
        }
        foreach (['expected','pending','in_progress','succeeded','failed','unknown'] as $name) {
            $fields[] = new OA\Property(property:$name, type:'integer', minimum:0);
        }
        parent::__construct(type:'object', required:['data'], additionalProperties:false, properties:[
            new OA\Property(property:'data', type:'object', required:array_column($fields,'property'),
                properties:$fields, additionalProperties:false),
        ], example:'@runExample');
    }
}
