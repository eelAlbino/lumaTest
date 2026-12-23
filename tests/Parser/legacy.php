<?php

// Только ручной опыт. Старые классы подключаются из отдельного дерева без загрузки приложения.
require __DIR__.'/quality.php';
foreach (['AnswerParser','AnswerAddresses','BrandName','BrandDomain'] as $name) {
    require $argv[1].'/app/Support/'.$name.'.php';
}
$parser = new App\Support\AnswerParser;
$report = qualityReport(static function ($text, $participants, $urls) use ($parser) {
    $result = $parser->parse($text, $participants, $urls);

    return [array_column($result['mentions'], 'project_brand_id'), array_column($result['sources'], 'host')];
});
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
