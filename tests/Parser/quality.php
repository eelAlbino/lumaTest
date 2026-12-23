<?php

/** Проверяем целостность четырёх выборок перед оценкой. Порог качества не задан. */
use App\Parser\AnswerParser;
use App\Projects\Dictionary;

require_once __DIR__.'/score.php';

/** Проверяем сами манифесты и каждый файл до первого вызова parse. */
function verifyCorpus(): void
{
    foreach ([
        '' => '3e7e655b5ebcb5409c041b697a444c34d4f77ed0c1539fdd24779687e9697d5b',
        'v3/' => 'b93bd1881b6e7645020787187bae6571d9ed0a9d6892a9cb82f3925488b0ae13',
    ] as $folder => $hash) {
        $base = __DIR__.'/'.$folder;
        $manifest = $base.'SHA256SUMS';
        check($hash, hash_file('sha256', $manifest), $folder);
        foreach (file($manifest, FILE_IGNORE_NEW_LINES) as $entry) {
            [$expected, $file] = explode('  ', $entry);
            check($expected, hash_file('sha256', $base.$file), $file);
        }
    }
}

/** Адаптируем только имена полей и роль. У каждого набора свой кеш словарей. */
function qualityReport(?callable $baseline = null, ?array &$profile = null): array
{
    verifyCorpus();
    $known = fixture('projects.json')['projects'];
    foreach (fixture('v3/projects.json') as $project) {
        $brands = array_filter($project['participants'], fn ($p) => $p['role'] === 'brand');
        check(1, count($brands), 'brand');
        $control[$project['id']] = ['brand'=>reset($brands)['id'], 'participants'=>$project['participants']];
    }
    $seen = $overlap = [];
    foreach (['dev'=>100, 'holdout'=>50, 'v2'=>50, 'v3'=>100] as $set => $size) {
        $lines = file(__DIR__.($set === 'v3' ? '/v3/' : '/').$set.'.jsonl', FILE_IGNORE_NEW_LINES);
        check($size, count($lines), $set);
        foreach ($lines as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $key = Dictionary::key(Dictionary::normalize($row['text']));
            if ($set !== 'v3') {
                $seen[$key][] = $row['id'];
            } elseif (isset($seen[$key])) {
                $overlap[$row['id']] = $seen[$key];
            }
        }
        $times = $profile === null ? null : [];
        $sets[$set] = evaluate($set === 'v3' ? $control : $known, $lines, $baseline, $times);
        check($size, $sets[$set]['size'], $set);
        if ($times !== null) {
            sort($times);
            $profile[$set] = ['n'=>$size, 'p95_ns'=>$times[(int) ceil(.95 * $size) - 1],
                'median_ns'=>($times[$size/2 - 1] + $times[$size/2]) / 2];
        }
    }

    return ['parser'=>$baseline ? 'legacy' : AnswerParser::VERSION, 'sets'=>$sets, 'overlap'=>$overlap];
}

// Сохраняем автономный запуск 034.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    echo json_encode(qualityReport(), JSON_THROW_ON_ERROR), PHP_EOL;
}
