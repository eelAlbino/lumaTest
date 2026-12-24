<?php

$create = [
    'brand' => [
        'name' => 'Северный Ветер',
        'domain' => 'www.Sever-Veter.ru.',
        'aliases' => ['Сев. Ветер', 'СеверныйВетер'],
    ],
    'competitors' => [
        ['name' => 'Южный Ветер', 'domain' => 'yug.example'],
        ['name' => 'Штиль'],
    ],
];
$collision = $create;
$collision['competitors'][0]['aliases'] = ['сев.  ветер'];

return [
    'projectPage' => [
        'data' => [['id' => 42, 'name' => 'Северный Ветер', 'domain' => 'sever-veter.ru']],
        'meta' => ['page' => 1, 'per_page' => 20, 'has_more' => false],
    ],
    'invalidPage' => [
        'message' => 'Проверьте данные проекта.',
        'errors' => ['per_page' => ['Укажите целое число от 1 до 100.']],
    ],
    'create' => $create,
    'collision' => $collision,
    'created' => ['data' => [
        'id' => 42,
        'brand' => ['id' => 101, 'name' => 'Северный Ветер', 'domain' => 'sever-veter.ru', 'aliases' => ['Сев. Ветер', 'СеверныйВетер']],
        'competitors' => [
            ['id' => 102, 'name' => 'Южный Ветер', 'domain' => 'yug.example', 'aliases' => []],
            ['id' => 103, 'name' => 'Штиль', 'domain' => null, 'aliases' => []],
        ],
    ]],
    'invalid' => [
        'message' => 'Проверьте данные проекта.',
        'errors' => ['competitors.0.aliases.0' => ['Этот вариант уже используется основным брендом.']],
    ],
];
