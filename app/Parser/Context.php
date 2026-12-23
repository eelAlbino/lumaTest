<?php

namespace App\Parser;

use RuntimeException;

/** Ограниченная окрестность вхождения. Кавычки и регистр не определяют смысл. */
final class Context
{
    /** @return array{organization:string,groups:list<list<string>>} */
    private static function rules(): array
    {
        static $rules;

        return $rules ??= json_decode(file_get_contents(__DIR__.'/../../resources/parser/v'.AnswerParser::VERSION.'.json'),
            true, flags: JSON_THROW_ON_ERROR);
    }

    /** Выбираем пару признаков один раз на вариант словаря. */
    public static function signals(string $key): ?array
    {
        foreach (self::rules()['groups'] as [$pattern, $left, $right]) {
            if (self::matches("~$pattern~u", $key)) {
                return [$left, $right];
            }
        }

        return null;
    }

    /** Смещения в байтах. Срез выравниваем по границам UTF-8 без обхода всего префикса. */
    public static function reject(string $text, int $start, int $end, ?array $signals): bool
    {
        if (!$signals) {
            return false;
        }
        // Ограничиваем объём работы на совпадение. Далёкие подсказки за окном
        // в 120 байт теряются, поэтому омоним может пройти как название бренда.
        $from = max(0, $start - 120);
        while ((ord($text[$from]) & 192) === 128) {
            $from++;
        }
        $left = substr($text, $from, $start - $from);
        $right = mb_strcut(substr($text, $end, 124), 0, 120, 'UTF-8');
        [$before, $after] = $signals;
        $org = self::rules()['organization'];
        if (self::matches("~\\b$org(?: [\\pL]+)?[ «„\"—-]*$~u", $left)) {
            return false;
        }

        return ($before && self::matches("~\\b(?:$before)\\b[^.!?;,\r\n]{0,40}\\z~u", $left))
            || self::matches("~\\A[ »”\"]*(?:$after)\\b~u", $right);
    }

    /** Ошибка движка не равна отсутствию совпадений. */
    private static function matches(string $pattern, string $text): bool
    {
        $result = preg_match($pattern, $text);
        if ($result === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return (bool) $result;
    }
}
