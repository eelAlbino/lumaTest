<?php

namespace App\Parser;

use App\Projects\Dictionary;
use RuntimeException;

/** Подготовленный словарь одного проекта. Между ответами факты не сохраняются. */
final class AnswerParser
{
    public const VERSION = 2;

    private array $domains = [];
    private array $variants = [];

    /** @param iterable<array{int|string,?string,int|string,string,bool}> $rows Участник, домен, ID варианта, ключ 029, основное имя. */
    public function __construct(iterable $rows)
    {
        foreach ($rows as [$owner, $domain, $id, $key, $primary]) {
            if ($domain !== null) {
                $this->domains[$domain] = $owner;
            }
            $word = '[\pL\pM\pN]';
            $pattern = "~(?<!$word)".preg_quote($key, '~')."(?!$word)~u";
            $this->variants[mb_strlen($key)][] = [$pattern, $owner, $id, $primary, Context::signals($key), $key];
        }
        krsort($this->variants);
    }

    /**
     * @param list<string> $metadata Точные адреса без переходов.
     * @return array{version:int,mentions:array<int|string,array{name:int|string|null,host:?string}>,
     *     sources:array<string,array{host:string,origin:string,owner:int|string|null}>}
     */
    public function parse(string $answer, array $metadata = []): array
    {
        $addresses = new Addresses($this->domains);
        $text = Dictionary::key(Dictionary::normalize($addresses->mask($answer, $metadata), true));
        $names = $this->names($text);
        $mentions = [];
        foreach ($names + $addresses->hosts as $owner => $_) {
            $mentions[$owner] = ['name' => $names[$owner][2] ?? null, 'host' => $addresses->hosts[$owner] ?? null];
        }

        return ['version' => self::VERSION, 'mentions' => $mentions, 'sources' => $addresses->sources];
    }

    /** @return array<int|string,array{bool,int,int|string}> Приоритет, позиция в байтах, ID варианта. */
    private function names(string $text): array
    {
        $names = [];
        $occupied = str_repeat("\0", strlen($text));
        foreach ($this->variants as $group) {
            $hits = [];
            foreach ($group as [$pattern, $owner, $id, $primary, $signals, $key]) {
                if (!str_contains($text, $key)) {
                    continue;
                }
                if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
                    throw new RuntimeException(preg_last_error_msg());
                }
                foreach ($matches[0] as [, $offset]) {
                    $hits[] = [$offset, $owner, $id, strlen($key), $primary, $signals];
                }
            }
            sort($hits);
            foreach ($hits as [$start, $owner, $id, $length, $primary, $signals]) {
                if (strspn($occupied, "\0", $start, $length) !== $length) {
                    continue;
                }
                // Даже погодная фраза занимает интервал и исключает вложенное имя.
                $end = $start + $length;
                for ($i = $start; $i < $end; $i++) {
                    $occupied[$i] = '1';
                }
                $priority = [!$primary, $start, $id];
                if ((!isset($names[$owner]) || $priority < $names[$owner])
                    && !Context::reject($text, $start, $end, $signals)) {
                    $names[$owner] = $priority;
                }
            }
        }

        return $names;
    }
}
