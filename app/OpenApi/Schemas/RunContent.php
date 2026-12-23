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
            new OA\Property(property:'mode', type:'string', enum:['offline','live']),
            new OA\Property(property:'report_url', type:'string'),
            new OA\Property(property:'status_url', type:'string'),
            new OA\Property(property:'status', type:'string', enum:['queued','running','completed','completed_with_errors']),
            new OA\Property(property:'providers', type:'array', minItems:2, maxItems:2,
                items:new OA\Items(type:'object', required:['provider','model','synthetic'], additionalProperties:false, properties:[
                    new OA\Property(property:'provider', type:'string', enum:['openai','gemini','stub']),
                    new OA\Property(property:'model', type:'string'),
                    new OA\Property(property:'synthetic', type:'boolean'),
                ])),
        ];
        foreach (['id','project_id','import_id'] as $name) {
            $fields[] = new OA\Property(property:$name, type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX);
        }
        foreach (['expected','pending','in_progress','succeeded','failed','unknown','live_limit','first_used','retry_used'] as $name) {
            $fields[] = new OA\Property(property:$name, type:'integer', minimum:0);
        }
        $fields[] = new OA\Property(property:'retry_remaining',type:'integer',minimum:0,nullable:true);
        $fields[] = new OA\Property(property:'waits',type:'array',items:new OA\Items(type:'object',
            required:['reason','count','next_check','manual'],additionalProperties:false,properties:[
                new OA\Property(property:'reason',type:'string'),
                new OA\Property(property:'count',type:'integer',minimum:1),
                new OA\Property(property:'next_check',type:'string',format:'date-time',nullable:true),
                new OA\Property(property:'manual',type:'boolean'),
            ]));
        $usage = [];
        foreach (['attempts','incomplete','input','output','total'] as $name) {
            $usage[] = new OA\Property(property:$name,type:'integer',minimum:0,
                nullable:in_array($name,['input','output','total'],true));
        }
        $fields[] = new OA\Property(property:'usage',type:'object',properties:$usage,
            required:array_column($usage,'property'),additionalProperties:false);
        parent::__construct(type:'object', required:['data'], additionalProperties:false, properties:[
            new OA\Property(property:'data', type:'object', required:array_column($fields,'property'),
                properties:$fields, additionalProperties:false),
        ], example:'@runExample');
    }
}
