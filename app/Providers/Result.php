<?php

namespace App\Providers;

/** Безопасные данные попытки. Отсутствие измерения обозначается null. */
final class Result
{
    /** @param list<string> $messages Независимые сообщения в исходном порядке.
     * @param array<string,int|array<string,int>>|null $usage Счётчики API без пересчёта.
     * @param list<array{origin:string,url:string}> $sources
     */
    public function __construct(
        public ?string $error = null,
        public ?int $status = null,
        public ?int $retrySeconds = null,
        public ?string $requestId = null,
        public ?string $responseId = null,
        public ?string $model = null,
        public ?array $usage = null,
        public array $messages = [],
        public array $sources = [],
    ) {}

    /** Группа для диагностики, решение о повторе принимает очередь. */
    public function category(): ?string
    {
        return match ($this->error) {
            null => null,
            'network','timeout','uncertain_result' => 'unknown',
            'rate_limit','server_error' => 'temporary',
            default => 'permanent',
        };
    }

    /** Сохраняем только измеренные категории, включая нули. */
    public function counters(mixed $usage, array $keys): void
    {
        foreach ($keys as $key) {
            $value = $usage->$key ?? null;
            if (is_int($value) && $value >= 0) {
                $this->usage[$key] = $value;
            }
        }
    }

    /** Не переносим произвольные строки диагностики в журнал. */
    public static function identifier(mixed $id): ?string
    {
        return is_string($id) && preg_match('~^[A-Za-z0-9._:/-]{1,200}$~D',$id) ? $id : null;
    }

    /** Ссылка из метаданных не означает проверку источника. */
    public function cite(string $origin, mixed $url): void
    {
        if (is_string($url) && preg_match('~^https?://~i',$url) && filter_var($url,FILTER_VALIDATE_URL)
            && parse_url($url,PHP_URL_USER) === null && !in_array(compact('origin','url'),$this->sources,true)) {
            $this->sources[] = compact('origin','url');
        }
    }

    /** Не публикуем частичный результат при отказе после первого фрагмента. */
    public function fail(string $error): self
    {
        $this->error = $error;
        $this->messages = $this->sources = [];
        return $this;
    }

    /** PostgreSQL не принимает NUL. Пробелы нужны для исходных границ текста. */
    public function complete(): self
    {
        $text = implode("\n",$this->messages);
        if (str_contains($text,"\0")) {
            return $this->fail('malformed');
        }
        return preg_match('/\S/u',$text) ? $this : $this->fail('empty');
    }
}
