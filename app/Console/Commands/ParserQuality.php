<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/** Локальная оценка фиксированных синтетических корпусов без обращения к хранилищам. */
final class ParserQuality extends Command
{
    protected $signature = 'parser:quality {--json} {--profile}';

    /** Публикуем результат только целиком. Время и диагностика идут в stderr. */
    public function handle(): int
    {
        $labels = require resource_path('quality.ru.php');
        try {
            require_once base_path('tests/Parser/quality.php');
            $profile = $this->option('profile') ? [] : null;
            $report = qualityReport(null, $profile);
            if ($profile !== null) {
                $profile['peak_bytes'] = memory_get_peak_usage(true);
                fwrite(STDERR, json_encode($profile, JSON_THROW_ON_ERROR).PHP_EOL);
            }
            if ($this->option('json')) {
                $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            } else {
                foreach ($report['sets'] as $set => $result) {
                    $this->summary($labels, $set, $result);
                }
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            fwrite(STDERR, $labels['failed'].' '.$e::class.PHP_EOL);

            return self::FAILURE;
        }
    }

    /** Округление только для чтения в терминале. */
    private function summary(array $labels, string $set, array $result): void
    {
        $this->line(sprintf($labels['summary'], $set, $result['complete'], $result['size'], $result['visibility_pp']));
        $this->line($labels['header']);
        foreach (['brand', 'others', 'hosts'] as $group) {
            [$tp, $fp, $fn, $p, $r, $f] = $result['totals'][$group];
            $rates = array_map(fn ($v) => $v === null ? '—' : sprintf('%.2f', 100 * $v), [$p,$r,$f]);
            $this->line($labels[$group]." | $tp $fp $fn | ".implode(' ', $rates));
        }
        $this->line($labels['errors'].implode(', ', array_keys($result['errors'])));
    }
}
