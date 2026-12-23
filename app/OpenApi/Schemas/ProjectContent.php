<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Общие части форм запроса и ответа. У сохранённых участников всегда есть ID и массив вариантов. */
final class ProjectContent extends OA\JsonContent
{
    /** Запрос допускает пропуск необязательных полей, ответ явно возвращает null и []. */
    public function __construct(bool $saved)
    {
        $fields = [
            new OA\Property(property: 'brand', type: 'object', additionalProperties: false,
                required: $saved ? ['id', 'name', 'domain', 'aliases'] : ['name', 'domain'],
                properties: self::fields($saved, false)),
            new OA\Property(property: 'competitors', type: 'array', minItems: 0, maxItems: 50,
                items: new OA\Items(type: 'object', additionalProperties: false,
                    required: $saved ? ['id', 'name', 'domain', 'aliases'] : ['name'],
                    properties: self::fields($saved, true))),
        ];
        if ($saved) {
            parent::__construct(type: 'object', additionalProperties: false, required: ['data'],
                properties: [new OA\Property(property: 'data', type: 'object', additionalProperties: false,
                    required: ['id', 'brand', 'competitors'], properties: [self::id(), ...$fields])],
                example: '@created');
        } else {
            parent::__construct(type: 'object', additionalProperties: false, required: ['brand', 'competitors'],
                properties: $fields, examples: [
                    new OA\Examples(example: 'create', summary: '@validExample', value: '@create'),
                    new OA\Examples(example: 'collision', summary: '@collisionExample', value: '@collision'),
                ]);
        }
    }

    /** Положительный bigint PostgreSQL. */
    private static function id(): OA\Property
    {
        return new OA\Property(property: 'id', type: 'integer', format: 'int64', minimum: 1, maximum: PHP_INT_MAX);
    }

    /** @return list<OA\Property> Длины считаются после очистки, исходная строка может быть длиннее. */
    private static function fields(bool $saved, bool $competitor): array
    {
        $fields = $saved ? [self::id()] : [];
        $fields[] = new OA\Property(property: 'name', type: 'string', description: '@name',
            minLength: 1, maxLength: $saved ? 150 : null);
        $fields[] = new OA\Property(property: 'domain', type: 'string', nullable: $competitor,
            description: '@domain', minLength: 1, maxLength: $saved ? 253 : null);
        $fields[] = new OA\Property(property: 'aliases', type: 'array', maxItems: 20,
            items: new OA\Items(type: 'string', description: '@name', minLength: 1, maxLength: $saved ? 150 : null));

        return $fields;
    }
}
