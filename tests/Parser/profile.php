<?php

/**
 * Ручное измерение после прогрева. Сравниваем обычный текст, длинный префикс,
 * частые совпадения и оборванную разметку. Все 41 повтор должны вернуть тот же
 * результат. Время и память выводятся для сравнения без порога прохождения.
 */

use App\Parser\AnswerParser;

require __DIR__.'/bootstrap.php';

// 51 участник, по 20 дополнительных вариантов. Подготовка вне измерения.
for ($i = 0; $i < 51; $i++) {
    $participants[] = ['id' => $i, 'name' => "Firm$i", 'domain' => "firm$i.example",
        'aliases' => array_map(fn ($n) => "Alias$i-$n", range(1, 20))];
}
$parser = new AnswerParser(prepare($participants));
echo PHP_VERSION, ' ', PHP_OS_FAMILY, ' ', INTL_ICU_VERSION, PHP_EOL;
foreach ([
    'regular' => str_repeat('Firm3 and Alias2-10 https://firm4.example/a ', 20),
    'long' => str_repeat('Another ordinary answer without matches. ', 2500).'Firm50',
    'dense' => str_repeat('Firm3 Alias2-10 ', 6000),
    'broken' => str_repeat('[Firm3](https://firm1.example/(( ', 3000),
] as $kind => $text) {
    $warm = $parser->parse($text);
    $times = [];
    memory_reset_peak_usage();
    $baseline = memory_get_usage();
    for ($i = 0; $i < 41; $i++) {
        $start = hrtime(true);
        $result = $parser->parse($text);
        $times[] = (hrtime(true) - $start) / 1e6;
        check($warm, $result, $kind);
    }
    sort($times);
    printf("%s %d %.3f %.3f %d %d\n", $kind, strlen($text), $times[20], $times[38],
        memory_get_peak_usage(), memory_get_peak_usage() - $baseline);
}
