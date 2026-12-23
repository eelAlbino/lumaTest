<?php

namespace App\Http;

/** Каноническая десятичная запись положительного ID PostgreSQL. */
final class PositiveBigint
{
    /** Фрагмент регулярного выражения для Route::where без собственных якорей. */
    public static function pattern(): string
    {
        $max = '9223372036854775807';
        $patterns = ['[1-9][0-9]{0,17}', $max];

        // У 19 цифр порядок задаёт первое отличие. Например, 9199999999999999999
        // меньше максимума уже по второй цифре (1 < 2), дальше допустимы любые цифры.
        foreach (str_split($max) as $index => $digit) {
            $min = $index === 0 ? 1 : 0;
            if ($digit > $min) {
                $prefix = substr($max, 0, $index);
                $remaining = strlen($max) - $index - 1;
                $patterns[] = sprintf('%s[%d-%d][0-9]{%d}', $prefix, $min, $digit - 1, $remaining);
            }
        }

        return '(?:'.implode('|', $patterns).')';
    }
}
