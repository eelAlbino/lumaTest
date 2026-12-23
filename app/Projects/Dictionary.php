<?php

namespace App\Projects;

use Normalizer;

/** Единые правила сравнения для словаря. null означает недопустимое значение. */
final class Dictionary
{
    /** NFC и пробелы без ограничения длины. В ответе перенос отделяет контексты. */
    public static function normalize(string $text, bool $lines = false): string
    {
        $value = preg_replace($lines ? '/[^\S\r\n]+/u' : '/\s+/u', ' ', $text);
        if ($value === null || ($result = Normalizer::normalize($value)) === false) {
            throw new \RuntimeException(preg_last_error_msg());
        }

        return trim($result, ' ');
    }

    /** Ключ сравнения уже нормализованного текста. */
    public static function key(string $text): string
    {
        return Normalizer::normalize(mb_strtolower($text));
    }

    /** @return array{display_name:string,name_key:string}|null Регистр сохраняется только для отображения. */
    public static function name(mixed $value): ?array
    {
        if (!is_string($value) || str_contains($value, "\0")) {
            return null;
        }
        $display = self::normalize($value);
        if ($display === '' || mb_strlen($display) > 150) {
            return null;
        }

        return ['display_name' => $display, 'name_key' => self::key($display)];
    }

    /** Проверяем после IDNA, поскольку Unicode может скрывать точки и цифры адреса. DNS не нужен. */
    public static function domain(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || str_contains($value, "\0")) {
            return null;
        }

        $ascii = idn_to_ascii($value, IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ
            | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info);
        if ($ascii === false || $info['errors'] !== 0) {
            return null;
        }
        $domain = preg_replace('/^(?:www\.)+|\.$/D', '', strtolower($ascii));
        if (strlen($domain) > 253 || !str_contains($domain, '.')
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        // Браузеры могут трактовать сокращённую и шестнадцатеричную запись как IPv4.
        $number = '(?:[0-9]+|0x[0-9a-f]*)';
        return preg_match("/^$number(?:\.$number){1,3}$/D", $domain) ? null : $domain;
    }
}
