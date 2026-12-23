<?php

declare(strict_types=1);

// Автономная проверка заранее заполненных фрагментов отчёта. Без Laravel и БД.
function fixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__."/fixtures/report/$name.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** Сравниваем и типы, чтобы не спутать ноль с отсутствием результата. */
function checkValue(mixed $expected, mixed $actual, string $field): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("$field: ".json_encode($expected).' != '.json_encode($actual));
    }
}

/** Проверяем арифметику уже заданной доли, включая округление и границы. */
function checkRatio(int $hits, int $size, mixed $value, string $field): void
{
    checkValue(true, 0 <= $hits && $hits <= $size, $field);
    checkValue($size ? round($hits / $size, 4) : null, is_int($value) ? (float) $value : $value, $field);
}

$input = fixture('input');
$reports = fixture('expected');
checkValue(array_keys($input['cases']), array_keys($reports), 'cases');

foreach ($reports as $case => $report) {
    $plan = $input['cases'][$case];
    $offline = $plan['mode'] === 'offline';
    $summary = $report['summary'];
    $scope = $report['ranking_scope'];
    $providers = $report['providers'];
    checkValue(['openai', 'stub'], array_column($providers, 'provider'), $case);
    checkValue([$offline, true], array_column($providers, 'synthetic'), $case);
    foreach ($providers as $provider) {
        $rows = $plan[$provider['provider']];
        checkValue([], array_values(array_diff($rows, array_keys($input['answers']))), $case);
        checkValue(count($rows), $provider['expected'], $case);
        checkRatio($provider['brand_hits'], $provider['analyzed'], $provider['visibility'], "$case visibility");
        checkRatio($provider['analyzed'], $provider['expected'], $provider['coverage'], "$case coverage");
    }

    checkValue($summary['expected'], $summary['pending'] + $summary['in_progress'] + $summary['succeeded']
        + $summary['failed'] + $summary['unknown'], "$case plan");
    checkValue($summary['succeeded'], $summary['analyzed'] + $summary['unparsed'] + $summary['parse_failed'], $case);
    checkValue(true, $summary['reparse_failed'] <= $summary['analyzed'], $case);
    checkValue($summary['failed'] + $summary['parse_failed'], $summary['errors']['total'], $case);
    foreach (['failed', 'parse_failed'] as $field) {
        checkValue($summary[$field], $summary['errors'][$field], $case);
    }
    checkValue($summary['pending'] + $summary['in_progress'] + $summary['unparsed'] + $summary['parse_failed'] > 0,
        $summary['is_partial'], $case);
    checkValue($summary['analyzed'] < $summary['expected'], $summary['has_gaps'], $case);

    $included = $offline ? $providers : [$providers[0]];
    checkValue(array_column($included, 'provider'), $scope['providers'], $case);
    checkValue($offline, $scope['synthetic'], $case);
    foreach (['expected', 'analyzed'] as $field) {
        checkValue(array_sum(array_column($providers, $field)), $summary[$field], "$case summary.$field");
        checkValue(array_sum(array_column($included, $field)), $scope[$field], "$case scope.$field");
    }
    foreach ([$summary, $scope] as $sample) {
        checkValue($sample['analyzed'], array_sum($sample['parser_versions']), $case);
        checkValue(count($sample['parser_versions']) > 1, $sample['mixed_parser_versions'], $case);
    }
    checkRatio($scope['analyzed'], $scope['expected'], $scope['coverage'], "$case scope.coverage");
    foreach (['top_competitors' => 'visibility', 'top_domains' => 'answer_share'] as $top => $share) {
        foreach ($report[$top] as $row) {
            checkValue(true, $row['answers'] > 0, $case);
            checkRatio($row['answers'], $scope['analyzed'], $row[$share], "$case $top");
        }
    }
}

// Проверяем ручную разметку четырёх ответов, без алгоритма построения рейтинга.
$control = $reports['control'];
$rows = $input['cases']['control']['openai'];
$parsed = $input['parsed'];
checkValue(['one', 'two', 'bare', 'meta', 'broken', 'failed', 'unknown', 'pending'], $rows, 'control');
checkValue(array_fill(0, 8, 'stub'), $input['cases']['control']['stub'], 'control stub');
checkValue([500, 200], $input['answers']['two']['attempts'], 'recovery');
checkValue([500, 500, 500], $input['answers']['failed']['attempts'], 'failure');
checkValue(true, $parsed['broken']['error'], 'parse failure');
checkValue(4, $control['ranking_scope']['analyzed'], 'control sample');
checkValue([102, 103], array_column($control['top_competitors'], 'id'), 'competitors');
checkValue(['mayak.example', 'news.example'], array_column($control['top_domains'], 'host'), 'hosts');

foreach ([
    ['participants', 101, [1, 3], $control['providers'][0]['brand_hits']],
    ['participants', 102, [1, 2], $control['top_competitors'][0]['answers']],
    ['participants', 103, [2], $control['top_competitors'][1]['answers']],
    ['sources', 'mayak.example', [1, 4], $control['top_domains'][0]['answers']],
    ['sources', 'news.example', [1, 2], $control['top_domains'][1]['answers']],
] as [$field, $key, $lines, $count]) {
    checkValue(count($lines), $count, "control $key");
    foreach ([1, 2, 3, 4] as $line) {
        checkValue(in_array($line, $lines, true), in_array($key, $parsed[$rows[$line - 1]][$field], true), "$key line $line");
    }
}

// Отрицательные примеры дают правдоподобные доли в диапазоне от нуля до единицы.
$wrongScope = round(2 / $control['summary']['analyzed'], 4);
$rawLinks = array_merge($parsed['one']['sources'], $parsed['two']['sources']);
$duplicates = array_count_values($rawLinks)['news.example'];
checkValue(4, $duplicates, 'raw links');
checkValue(false, $wrongScope === $control['top_competitors'][0]['visibility'], 'wrong denominator');
checkValue(false, $duplicates === $control['top_domains'][1]['answers'], 'duplicate sources');

echo count($reports)." cases OK\n";
