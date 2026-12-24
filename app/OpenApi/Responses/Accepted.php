<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Регистрация или повтор с адресом состояния. */
final class Accepted extends OA\Response
{
    /** Текст Location генератор берёт из схемы соответствующей операции. */
    public function __construct(string $description, OA\JsonContent $content, int $status = 202)
    {
        parent::__construct(response:$status, description:$description, content:$content,
            headers:[new OA\Header(header:'Location', required:true, schema:new OA\Schema(type:'string'))]);
    }
}
