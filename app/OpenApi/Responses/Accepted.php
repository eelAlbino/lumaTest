<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Регистрация или повтор с адресом состояния. */
final class Accepted extends OA\Response
{
    /** Описания ответа и ссылки берём из каталога. */
    public function __construct(string $description, OA\JsonContent $content, string $link, int $status = 202)
    {
        parent::__construct(response:$status, description:$description, content:$content,
            headers:[new OA\Header(header:'Location', description:$link, required:true, schema:new OA\Schema(type:'string'))]);
    }
}
