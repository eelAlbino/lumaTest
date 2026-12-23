<?php

namespace App\Console\Commands;

use App\Imports\ImportFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Подбирает временные файлы и копии после аварийного завершения. */
final class CleanImports extends Command
{
    protected $signature = 'imports:clean {--dry-run} {--hours=1}';

    /** Повторная проверка под исключительной блокировкой на один файл. */
    public function handle(): int
    {
        $hours = filter_var($this->option('hours'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$hours) {
            return 1;
        }
        $before = time() - $hours * 3600;
        $dir = ImportFiles::locked(LOCK_SH, fn ($dir) => $dir);
        foreach (new \DirectoryIterator($dir) as $entry) {
            if (!preg_match('/^[a-f0-9]{32}(?:\.part)?$/D', $entry->getFilename())) {
                continue;
            }
            $path = $entry->getPathname();
            ImportFiles::locked(LOCK_EX, function () use ($path, $before) {
                clearstatcache(true, $path);
                if (is_link($path) || !is_file($path) || filemtime($path) > $before) {
                    return;
                }
                if (!DB::table('prompt_imports')->where('path', $path)->whereIn('status', ['pending','processing'])->exists()) {
                    $this->line(basename($path));
                    if (!$this->option('dry-run')) {
                        unlink($path);
                    }
                }
            });
        }
        return 0;
    }
}
