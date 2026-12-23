<?php

// Генератор пишет в stdout. Перед каждой десятой строкой добавляем пустую.
$count = (int) ($argv[1] ?? 10001);
$length = (int) ($argv[2] ?? 32);
if ($length < 10 || $length > 16384 || $count < 1) {
    exit(1);
}
for ($i = 1; $i <= $count; $i++) {
    if ($i % 10 === 0) {
        echo "\n";
    }
    echo str_pad("row-$i", $length, 'x'), "\n";
}
