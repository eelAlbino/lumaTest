<?php

/**
 * Ручная проверка без БД. Для пар текстов сравниваем точные наборы участников.
 * Отдельно различаем имя и домен, путь и источник, совпавшие и разные URL.
 * При пересечении выигрывает длинный вариант, при равенстве — ранний.
 * Повреждённый UTF-8 должен вызвать исключение.
 */

use App\Parser\AnswerParser;

require __DIR__.'/bootstrap.php';

foreach (fixture('projects.json')['projects'] as $key => $project) {
    $parsers[$key] = new AnswerParser(prepare($project['participants']));
}
foreach (fixture('pairs.json') as [$key, $text, $expected]) {
    $actual = array_keys($parsers[$key]->parse($text)['mentions']);
    sort($actual);
    check($expected, $actual, $text);
}

// Каналы независимы, значимые знаки остаются в ключе URL.
$p = $parsers['tech'];
$url = 'https://WWW.Fox.example./A_(b)?';
$r = $p->parse("[FoxLab]($url),[Doc](https://a.org/a.)<https://b.org/x>", [$url, 'https://byte.example/x)']);
check(['fox' => ['name' => 'fox-2', 'host' => 'fox.example']], $r['mentions'], 'both');
check([
    $url => ['host' => 'fox.example', 'origin' => 'both', 'owner' => 'fox'],
    'https://a.org/a.' => ['host' => 'a.org', 'origin' => 'text', 'owner' => null],
    'https://b.org/x' => ['host' => 'b.org', 'origin' => 'text', 'owner' => null],
    'https://byte.example/x)' => ['host' => 'byte.example', 'origin' => 'metadata', 'owner' => 'byte'],
], $r['sources'], 'urls');
check([], $p->parse('byte.example https://x:12 https://127.0.0.1 https://user@fox.example')['sources'], 'invalid');
check('fox-0', $p->parse(str_repeat('a ', 100).'FoxLab Fox Lab')['mentions']['fox']['name'], 'main');
check(['mini'], array_keys($parsers['food']->parse('https://mini.xn--e1afmkfd.xn--p1ai')['mentions']), 'idn');

// Второе совпадение начинается позже, но длиннее первого.
$overlap = new AnswerParser([[1,'x.org',1,'a b',true],[2,'y.org',2,'b ccc',true]]);
check([2], array_keys($overlap->parse('a b ccc')['mentions']), 'overlap');
try {
    $p->parse("\xff");
    throw new LogicException('utf8');
} catch (RuntimeException) {
}


// Сохранение путей и объединение только одинаковых URL.
$urls = ['https://fox.example/A?', 'https://fox.example/a?', 'https://fox.example/a.'];
check($urls, array_keys($p->parse('', [...$urls, ...$urls])['sources']), 'distinct');
check([], $p->parse('custom:ByteBox path/ByteBox ?q=FoxLab #FoxLab')['mentions'], 'paths');
check(['https://a.org', 'https://b.org'], array_keys($p->parse('https://a.org,https://b.org.')['sources']), 'adjacent');
check(['https://a.org/a_(b)'], array_keys($p->parse('(https://a.org/a_(b)).')['sources']), 'balanced');
check(null, $parsers['air']->parse(fixture('pairs.json')[0][1].' sever-veter.ru')['mentions']['north']['name'], 'independent');
check('plus-1', $p->parse('Code Plus')['mentions']['plus']['name'], 'alias');
check(2, $p->parse('')['version'], 'version');
check([1], array_keys((new AnswerParser([[2,'y.org',2,'b c',true],[1,'x.org',1,'a b',true]]))->parse('a b c')['mentions']), 'tie');

// Ранний алиас короче позднего. Повтор URL в метаданных сохраняет оба канала.
$aliases = new AnswerParser([[3,'a.org',4,'aa',false],[3,'a.org',5,'long',false]]);
check(4, $aliases->parse('Aa Long')['mentions'][3]['name'], 'earliest');
check('both', $p->parse("<$url>", [$url, $url])['sources'][$url]['origin'] ?? null, 'repeat');
echo "OK\n";
