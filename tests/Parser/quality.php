<?php

/**
 * Ручная оценка без БД. Проверяем размер dev, отложенного holdout и набора v2.
 * Печатаем метрики и расхождения по каждому набору и в целом. Ошибка размера
 * прерывает запуск, числового порога качества здесь нет.
 */

require __DIR__.'/score.php';

$projects = fixture('projects.json')['projects'];
$all = [];
foreach (['dev' => 100, 'holdout' => 50, 'v2' => 50] as $set => $size) {
    $lines = file(__DIR__."/$set.jsonl", FILE_SKIP_EMPTY_LINES);
    check($size, count($lines), $set);
    $report[$set] = evaluate($projects, $lines);
    array_push($all, ...$lines);
}
$report['all'] = evaluate($projects, $all);
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
