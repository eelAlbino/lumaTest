<?php

/**
 * Самопроверка метрик перед оценкой. Дубликат ID не увеличивает число попаданий,
 * на пустых множествах доли не определены. В отчёте отдельно видны ложные
 * и пропущенные совпадения бренда, конкурентов, всех участников и хостов.
 */

use App\Parser\AnswerParser;

require __DIR__.'/bootstrap.php';

/** Учитываем каждый ID или хост один раз на ответ. */
function counts(array $expected, array $found): array
{
    $expected = array_unique($expected);
    $found = array_unique($found);

    return [count(array_intersect($expected, $found)), count(array_diff($found, $expected)),
        count(array_diff($expected, $found))];
}

/** Проценты по суммарным счётчикам, null при отсутствии знаменателя. */
function metrics(int $tp, int $fp, int $fn): array
{
    $rate = fn ($n, $d) => $d ? round(100 * $n / $d, 2) : null;

    return [$tp, $fp, $fn, $rate($tp, $tp + $fp), $rate($tp, $tp + $fn), $rate(2 * $tp, 2 * $tp + $fp + $fn)];
}

check([3,1,2,75.0,60.0,66.67], metrics(...counts([1,2,3,4,5], [1,2,3,3,6])), 'micro');
check([0,0,0,null,null,null], metrics(...counts([], [])), 'empty');

/** Сравниваем только после вызова, эталон в парсер не передаётся. */
function evaluate(array $projects, iterable $lines): array
{
    $totals = $exact = $errors = [];
    $size = $complete = 0;
    foreach ($lines as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $key = $row['project'];
        $project = $projects[$key];
        $brand = [$project['brand']];
        $parser = $parsers[$key] ??= new AnswerParser(prepare($project['participants']));
        $result = $parser->parse($row['text'], $row['metadata_urls']);
        $found = array_keys($result['mentions']);
        $expected = $row['expected_mentions'];
        $size++;
        foreach ([
            'brand' => [array_intersect($expected, $brand), array_intersect($found, $brand)],
            'others' => [array_diff($expected, $brand), array_diff($found, $brand)],
            'mentions' => [$expected, $found],
            'hosts' => [$row['expected_hosts'], array_column($result['sources'], 'host')],
        ] as $group => [$truth, $actual]) {
            $delta = counts($truth, $actual);
            foreach ($delta as $i => $value) {
                $totals[$group][$i] = ($totals[$group][$i] ?? 0) + $value;
            }
            $match = !$delta[1] && !$delta[2];
            $exact[$group] = ($exact[$group] ?? 0) + (int) $match;
            if (!$match) {
                $errors[$row['id']][$group] = [array_values(array_diff($actual, $truth)), array_values(array_diff($truth, $actual))];
            }
        }
        $complete += (int) !isset($errors[$row['id']]);
    }
    foreach ($totals as $group => $values) {
        $totals[$group] = [...metrics(...$values), $exact[$group]];
    }

    return compact('size', 'totals', 'complete', 'errors');
}
