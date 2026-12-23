<?php

namespace App\OpenApi\Parameters;

use App\Imports\RegisterImport;
use OpenApi\Attributes as OA;

/** Обязательный ключ регистрации импорта и замера. */
final class IdempotencyKey extends OA\Parameter
{
    /** Шаблон общий с HTTP-валидацией. */
    public function __construct()
    {
        parent::__construct(name:'Idempotency-Key', in:'header', required:true,
            schema:new OA\Schema(type:'string', pattern:RegisterImport::KEY), example:'demo-01');
    }
}
