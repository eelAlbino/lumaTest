<?php

/**
 * CI разбирает PHP-токены. Кириллица вне комментария останавливает проверку
 * с путём и номером строки. Переводы и файлы данных в resources исключены.
 */

// Проверяем токены исходников без зависимостей, каталогов переводов и данных.
$files = ['artisan'];
foreach (['app', 'bootstrap', 'public', 'routes', 'tests', 'tools', 'config', 'database'] as $dir) {
    if (!is_dir($dir)) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
        if ($file->getExtension() === 'php' && !str_starts_with($file->getPathname(), 'bootstrap/cache/')) {
            $files[] = $file->getPathname();
        }
    }
}

foreach ($files as $path) {
    foreach (PhpToken::tokenize(file_get_contents($path), TOKEN_PARSE) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT]) && preg_match('/\p{Cyrillic}/u', $token->text)) {
            fwrite(STDERR, "$path:$token->line\n");
            exit(1);
        }
    }
}
