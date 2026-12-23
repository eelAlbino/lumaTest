<?php

require __DIR__.'/score.php';

// Ручные множества без парсера. Проверяем повторы, частичное совпадение и пустую группу.
check([1, 1, 0, 0.5, 1, 2/3], metrics(...counts([1,1], [1,2,2])), 'precision');
check([0, 0, 0, null, null, null], metrics(0,0,0), 'empty');
check([0, 1, 0, 0, null, 0], metrics(0,1,0), 'extra');
check([0, 0, 1, null, 0, 0], metrics(0,0,1), 'missing');

$sample = ['id'=>'a', 'category'=>'x', 'brand'=>1, 'expected_mentions'=>[1,2],
    'expected_hosts'=>['a.test'], 'found'=>[2,3], 'hosts'=>['a.test','a.test']];
$second = array_replace($sample, ['id'=>'b','category'=>'y','found'=>[1,2]]);
$result = summarize([$sample, $second]);
check(1, $result['complete'], 'exact');
check(2, $result['size'], 'size');
check(-50, $result['visibility_pp'], 'shift');
check([2,1,0,2/3,1,4/5,1], $result['totals']['others'], 'micro');
check([[],[1]], $result['errors']['a']['brand'], 'brand');
check(1, $result['categories']['y']['complete'], 'category');
check(2, $result['totals']['hosts'][0], 'unique');
foreach ([[], [$sample,$sample]] as $invalid) {
    try {
        summarize($invalid);
        throw new LogicException('accepted');
    } catch (UnexpectedValueException) {
    }
}

// Одно имя в двух проектах получает разные ID, третий ответ не наследует второй.
$projects = $lines = [];
foreach ([1,2,1] as $i => $key) {
    $projects[$key] = ['brand'=>$key, 'participants'=>[
        ['id'=>$key, 'name'=>'Sample', 'domain'=>'sample.example', 'aliases'=>[]],
    ]];
    $lines[] = json_encode(['id'=>"case-$i", 'category'=>'x', 'project'=>$key,
        'text'=>$i === 2 ? 'none' : 'Sample', 'metadata_urls'=>[],
        'expected_mentions'=>$i === 2 ? [] : [$key], 'expected_hosts'=>[]], JSON_THROW_ON_ERROR);
}
check(3, evaluate($projects, $lines)['complete'], 'isolation');
try {
    evaluate($projects, $lines, fn () => throw new RuntimeException('parse'));
    throw new LogicException('ignored');
} catch (RuntimeException $e) {
    check('parse', $e->getMessage(), 'failure');
}

// В синтетическом словаре есть также вложенный конкурент. Сверяем основание
// каждого попадания, чтобы ложное основное имя не скрыло алиас или ссылку.
$air = new App\Parser\AnswerParser(prepare(fixture('projects.json')['projects']['air']['participants']));
$weather = fixture('weather.json');
foreach ($weather['forecast'] as $forecast) {
    check([], $air->parse($forecast)['mentions'], $forecast);
    foreach ([$forecast.' '.$weather['airline'], $weather['airline'].' '.$forecast] as $text) {
        check(['north'=>['name'=>'north-0','host'=>null]], $air->parse($text)['mentions'], $text);
    }
}
foreach ($weather['cases'] as [$text, $expected]) {
    check($expected, $air->parse($text)['mentions'], $text);
}
