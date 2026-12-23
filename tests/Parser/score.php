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

/** Доли по суммарным счётчикам, null при отсутствии знаменателя. */
function metrics(int $tp, int $fp, int $fn): array
{
    $rate = fn ($n, $d) => $d ? $n / $d : null;

    return [$tp, $fp, $fn, $rate($tp, $tp + $fp), $rate($tp, $tp + $fn), $rate(2 * $tp, 2 * $tp + $fp + $fn)];
}

/** Одна запись на ответ. Категории считаем из тех же предсказаний без повторного разбора. */
function summarize(array $samples, bool $split = true): array
{
    if (!$samples) {
        throw new UnexpectedValueException('empty');
    }
    $totals = $exact = $errors = $categories = $seen = [];
    $size = $complete = 0;
    foreach ($samples as $row) {
        if (isset($seen[$row['id']])) {
            throw new UnexpectedValueException($row['id']);
        }
        $seen[$row['id']] = true;
        if ($split) {
            $categories[$row['category']][] = $row;
        }
        $brand = [$row['brand']];
        $found = array_unique($row['found']);
        $expected = $row['expected_mentions'];
        $size++;
        foreach ([
            'brand' => [array_intersect($expected, $brand), array_intersect($found, $brand)],
            'others' => [array_diff($expected, $brand), array_diff($found, $brand)],
            'mentions' => [$expected, $found],
            'hosts' => [$row['expected_hosts'], array_unique($row['hosts'])],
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

    foreach ($categories as $name => $items) {
        $categories[$name] = summarize($items, false);
    }
    $visibility_pp = 100 * ($totals['brand'][1] - $totals['brand'][2]) / $size;

    return compact('size', 'totals', 'complete', 'errors', 'visibility_pp', 'categories');
}


/**
 * Готовит словарь один раз на проект. Эталон не передаётся ни одному алгоритму.
 * Внешний адаптер возвращает пару списков (ID, хосты). Время только вокруг parse, в нс.
 */
function evaluate(array $projects, iterable $lines, ?callable $baseline = null, ?array &$times = null): array
{
    $samples = $parsers = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $key = $row['project'] ?? $row['project_id'];
        $project = $projects[$key] ?? throw new UnexpectedValueException($row['id']);
        $participants = $project['participants'];
        $expected = $row['expected_mentions'] ?? $row['expected_participant_ids'];
        $text = $row['text'];
        $urls = $row['metadata_urls'];
        if ($baseline) {
            [$found, $hosts] = $baseline($text, $participants, $urls);
        } else {
            $parser = $parsers[$key] ??= new AnswerParser(prepare($participants));
            $start = hrtime(true);
            $result = $parser->parse($text, $urls);
            if ($times !== null) {
                $times[] = hrtime(true) - $start;
            }
            $found = array_keys($result['mentions']);
            $hosts = array_column($result['sources'], 'host');
        }
        foreach ([$project['brand'], ...$expected, ...$found] as $id) {
            if (!in_array($id, array_column($participants, 'id'), true)) {
                throw new UnexpectedValueException($row['id']);
            }
        }
        $samples[] = ['id'=>$row['id'], 'category'=>$row['category'], 'brand'=>$project['brand'],
            'expected_mentions'=>$expected, 'expected_hosts'=>$row['expected_hosts'],
            'found'=>$found, 'hosts'=>$hosts];
    }

    return summarize($samples);
}
