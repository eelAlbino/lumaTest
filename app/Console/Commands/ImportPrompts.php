<?php

namespace App\Console\Commands;

use App\Imports\ImportBatch;
use App\Imports\RegisterImport;
use Illuminate\Console\Command;

/** Синхронно выполняем новый импорт. Чужой активный запуск оставляем владельцу. */
final class ImportPrompts extends Command
{
    protected $signature = 'prompts:import {project} {file} {--key=}';

    /** 0 — готово, 2 — работа продолжается, 1 — ошибка. */
    public function handle(RegisterImport $register, ImportBatch $batch): int
    {
        $messages = require resource_path('imports.ru.php');
        $start = hrtime(true);
        $source = $this->argument('file');
        try {
            if (str_contains($source, '://') || !is_file($source) || !is_readable($source)) {
                throw new \InvalidArgumentException();
            }
            [$row, $new] = $register($this->argument('project'), (string) $this->option('key'), $source, true);
            $this->line("ID $row->id");
            while ($new && in_array($row->status, ['pending','processing'], true)) {
                $next = $batch->advance($row->id);
                if (!$next || $next->failures) {
                    $row = $next ?? \Illuminate\Support\Facades\DB::table('prompt_imports')->find($row->id);
                    break;
                }
                $row = $next;
            }
        } catch (\Throwable $e) {
            $code = match (true) {
                $e instanceof \DomainException => 'idempotency_conflict',
                $e instanceof \LengthException => 'large',
                $e instanceof \InvalidArgumentException, $e instanceof \OutOfBoundsException => 'invalid',
                default => 'storage',
            };
            $this->error($code.' '.$messages[$code]);
            return 1;
        }

        $this->line(sprintf($messages['result'], $row->status, $row->imported_count, $row->skipped_count,
            (hrtime(true)-$start)/1e9, memory_get_peak_usage(true)/1048576, getrusage()['ru_maxrss']));
        if ($row->status === 'failed') {
            $this->error($row->error_code.' '.$messages[$row->error_code].' '.sprintf($messages['line'], $row->error_line ?? '-'));
            return 1;
        }
        if ($row->status !== 'ready') {
            $this->line(sprintf($messages['busy'], "/api/projects/$row->project_id/imports/$row->id"));
            return 2;
        }
        return 0;
    }
}
