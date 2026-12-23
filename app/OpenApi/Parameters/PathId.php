<?php

namespace App\OpenApi\Parameters;

use OpenApi\Attributes as OA;

/** Положительный bigint в URL. */
final class PathId extends OA\Parameter
{
    /** Имя совпадает с переменной маршрута. */
    public function __construct(string $name)
    {
        parent::__construct(name:$name, in:'path', required:true,
            schema:new OA\Schema(type:'integer', format:'int64', minimum:1, maximum:PHP_INT_MAX));
    }
}
