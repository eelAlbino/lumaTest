<?php

namespace App\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Общие ограничения HTTP. Время всей попытки измеряет ExecuteRequest. */
final class Transport
{
    /** @param callable(Response,Result):Result $parse Разбор принадлежит адаптеру. */
    public static function post(object $input, string $url, array $headers, array $body, callable $parse): Result
    {
        try {
            $response = Http::withoutRedirecting()->connectTimeout($input->connect_seconds)
                ->timeout($input->timeout_seconds)->withHeaders($headers)->post($url,$body);
        } catch (ConnectionException) {
            return new Result('network');
        }
        return $parse($response,new Result(status:$response->status(),
            retrySeconds:\App\Runs\Retry::seconds($response->header('Retry-After'),time())));
    }

    /** Общие статусы после проверки специальных кодов API. */
    public static function error(int $status): string
    {
        return match ($status) {
            400=>'bad_request', 401=>'authentication', 403=>'access_denied', 404=>'model_not_found',
            429=>'rate_limit', 500,502,503,504=>'server_error',
            default=>$status>=300 && $status<400 ? 'redirect' : 'unsupported',
        };
    }
}
