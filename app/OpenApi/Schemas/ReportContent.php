<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Общие счётчики обязательны в сводке и у каждой позиции. */
final class ReportContent extends OA\JsonContent
{
    /** Собираем независимые экземпляры атрибутов для каждого уровня. */
    public function __construct()
    {
        $fields = [
            ...self::counts('id','project_id','import_id'),
            new OA\Property(property:'mode',type:'string',enum:['live','offline']),
            new OA\Property(property:'status',type:'string',enum:['queued','running','completed','completed_with_errors']),
            self::record('brand',[...self::counts('id'),self::text('name')]),
            self::record('summary',self::summary()),
            self::records('providers',[
                ...self::summary(),self::text('provider'),self::text('model'),self::flag('synthetic'),
                self::records('actual_models',[self::text('model'),...self::counts('answers')]),
                ...self::counts('brand_hits'),self::ratio('visibility'),
            ],2,2),
            self::record('ranking_scope',[
                ...self::sample(),self::flag('synthetic'),
                new OA\Property(property:'providers',type:'array',items:new OA\Items(type:'string')),
            ]),
            self::records('top_competitors',[...self::counts('id','answers'),self::text('name'),self::ratio('visibility')],0,10),
            self::records('top_domains',[...self::counts('answers'),self::text('host'),self::ratio('answer_share')],0,10),
        ];
        parent::__construct(type:'object',required:['data'],additionalProperties:false,
            properties:[self::record('data',$fields)],example:'@reportExample');
    }

    /** Размер выборки и распределение по версиям. */
    private static function sample(): array
    {
        return [...self::counts('expected','analyzed'),self::ratio('coverage'),self::flag('mixed_parser_versions'),
            new OA\Property(property:'parser_versions',type:'object',additionalProperties:new OA\AdditionalProperties(type:'integer',minimum:1))];
    }

    /** Состояние исполнения и полнота разбора. */
    private static function summary(): array
    {
        return [...self::sample(),...self::counts('pending','in_progress','succeeded','failed','unknown',
            'unparsed','missing_answers','parse_failed','reparse_failed'),self::flag('is_partial'),self::flag('has_gaps'),
            self::record('errors',self::counts('total','failed','parse_failed'))];
    }

    /** Закрытая схема вложенного объекта. */
    private static function record(string $name,array $fields): OA\Property
    {
        return new OA\Property(property:$name,type:'object',properties:$fields,
            required:array_column($fields,'property'),additionalProperties:false);
    }

    /** Ограничения длины задаются отдельно для позиций и рейтингов. */
    private static function records(string $name,array $fields,int $min=0,?int $max=null): OA\Property
    {
        $items = new OA\Items(type:'object',properties:$fields,required:array_column($fields,'property'),additionalProperties:false);
        return $max === null ? new OA\Property(property:$name,type:'array',items:$items)
            : new OA\Property(property:$name,type:'array',items:$items,minItems:$min,maxItems:$max);
    }

    /** Неотрицательные целые числа. */
    private static function counts(string ...$names): array
    {
        return array_map(fn ($name)=>new OA\Property(property:$name,type:'integer',minimum:0),$names);
    }

    /** Доля отсутствует при нулевом знаменателе. */
    private static function ratio(string $name): OA\Property
    {
        return new OA\Property(property:$name,type:'number',minimum:0,maximum:1,nullable:true);
    }

    /** Обязательная строка. */
    private static function text(string $name): OA\Property
    {
        return new OA\Property(property:$name,type:'string');
    }

    /** Обязательный флаг. */
    private static function flag(string $name): OA\Property
    {
        return new OA\Property(property:$name,type:'boolean');
    }
}
