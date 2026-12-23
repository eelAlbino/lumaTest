<?php

namespace App\OpenApi\Responses;

use OpenApi\Attributes as OA;

/** Первая регистрация с адресом состояния. */
final class Accepted extends OA\Response
{
    /** Описания ответа и ссылки берём из каталога. */
    public function __construct(string $description, OA\JsonContent $content, string $link)
    {
        parent::__construct(response:202, description:$description, content:$content,
            headers:[new OA\Header(header:'Location', description:$link, schema:new OA\Schema(type:'string'))]);
    }
}
