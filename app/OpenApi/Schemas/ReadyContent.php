<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

/** Единая форма тела для обоих исходов проверки готовности. */
final class ReadyContent extends OA\JsonContent
{
    /** Значение примера зависит от HTTP-статуса. */
    public function __construct(bool $ready)
    {
        parent::__construct(
            type: 'object',
            required: ['ready'],
            properties: [new OA\Property(property: 'ready', type: 'boolean')],
            additionalProperties: false,
            example: ['ready' => $ready],
        );
    }
}
