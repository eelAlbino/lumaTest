<?php

namespace App\Parser;

use App\Projects\Dictionary;
use RuntimeException;

/** Одноразовый сборщик ссылок одного ответа. В сеть не обращается. */
final class Addresses
{
    /** @var array<string,array{host:string,origin:string,owner:int|string|null}> */
    public array $sources = [];

    /** @var array<int|string,string> Первый видимый хост участника. */
    public array $hosts = [];

    /** @param array<string,int|string> $domains Канонические домены 029. */
    public function __construct(private readonly array $domains) {}

    /** @param list<string> $metadata Возвращает текст с непреодолимыми для имён разделителями. */
    public function mask(string $text, array $metadata): string
    {
        $pattern = <<<'REGEX'
~(?<![\pL\pM\pN_.@-])
(?:
    [a-z][a-z0-9+.-]*:(?=\S)
    |[a-z0-9_-]+/(?=\S)
    |[\pL\pM\pN_.%+-]+@
    |[\pL\pM\pN_-]++[.。．｡](?=[\pL\pM\pN_-])
    |[/\#?](?=\S)
)
(?:(?![,;](?:https?://|\[))[^\s<>"«»\[\]])*+
~iux
REGEX;
        $masked = preg_replace_callback($pattern, function ($match) use ($text) {
            [$token, $offset] = $match[0];
            $before = substr($text, max(0, $offset - 2), min(2, $offset));
            $explicit = str_ends_with($before, '<');
            $depth = 0;
            for ($i = 0; $i < strlen($token); $i++) {
                if ($token[$i] === '(') {
                    $depth++;
                } elseif ($token[$i] === ')' && --$depth < 0) {
                    $explicit = $before === '](';
                    break;
                }
            }
            $url = substr($token, 0, $i);
            if (!$explicit) {
                $url = rtrim($url, '.,;:!?');
            }
            $this->record($url, 'text');

            return "\n".substr($token, $i);
        }, $text, flags: PREG_OFFSET_CAPTURE);
        if ($masked === null) {
            throw new RuntimeException(preg_last_error_msg());
        }
        foreach ($metadata as $url) {
            $this->record($url, 'metadata');
        }

        return $masked;
    }

    /** Проверяем authority целиком до выделения пути. Порт и userinfo запрещены. */
    private function record(string $url, string $channel): void
    {
        $ok = preg_match('~\A(https?://)?([^/?#:@\s\\\\]+)(?:[/?#][^\s\\\\]*)?\z~iu', $url, $parts);
        if ($ok === false) {
            throw new RuntimeException(preg_last_error_msg());
        }
        if (!$ok || ($host = Dictionary::domain($parts[2])) === null) {
            return;
        }
        $suffix = $host;
        while (!isset($this->domains[$suffix]) && ($dot = strpos($suffix, '.')) !== false) {
            $suffix = substr($suffix, $dot + 1);
        }
        $owner = $this->domains[$suffix] ?? null;
        if ($channel === 'text' && $owner !== null) {
            $this->hosts[$owner] ??= $host;
        }
        if ($parts[1] !== '') {
            $previous = $this->sources[$url]['origin'] ?? $channel;
            $origin = $previous === $channel ? $channel : 'both';
            $this->sources[$url] = compact('host', 'origin', 'owner');
        }
    }
}
