<?php

namespace App\Imports;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Ровно одна транзакция на пачку, включая чтение локальной копии. */
final class ImportBatch
{
    /** null означает занятость или ожидание повтора. При отказе БД восстановит диспетчер. */
    public function advance(int $id, bool $yield = false): ?object
    {
        $snapshot = null;
        try {
            $row = DB::transaction(function () use ($id, $yield, &$snapshot) {
                $row = DB::table('prompt_imports')->where('id', $id)->lock('for update skip locked')->first();
                if (!$row || in_array($row->status, ['ready','failed'], true)) {
                    return $row;
                }
                if ($row->failures && DB::scalar('select ?::timestamptz + interval \'10 seconds\' > now()', [$row->updated_at])) {
                    return null;
                }
                $snapshot = $row;
                return $this->read($row, $yield);
            });
        } catch (Throwable $e) {
            if (!$snapshot) {
                throw $e;
            }
            // После rollback другой процесс мог уже сохранить прогресс или завершить импорт.
            $row = DB::selectOne(<<<'SQL'
                UPDATE prompt_imports SET failures=failures+1, updated_at=clock_timestamp(),
                    next_dispatch_at=clock_timestamp()+interval '10 seconds',
                    status=CASE WHEN failures>=2 THEN 'failed' ELSE 'processing' END,
                    error_code=CASE WHEN failures>=2 THEN 'storage' END
                WHERE id=? AND byte_offset=? AND failures=? AND status IN ('pending','processing')
                RETURNING *
                SQL, [$id, $snapshot->byte_offset, $snapshot->failures]);
        }

        if ($row && in_array($row->status, ['ready','failed'], true)) {
            @unlink($row->path);
        }
        return $row;
    }

    /** Проверяем длину копии даже при EOF. Короткое чтение не должно дать ready. */
    private function read(object $row, bool $yield): object
    {
        $file = fopen($row->path, 'rb');
        try {
            if (fstat($file)['size'] !== $row->size_bytes || fseek($file, $row->byte_offset) !== 0) {
                throw new RuntimeException();
            }
            $offset = $row->byte_offset;
            $line = $row->imported_count + $row->skipped_count;
            $limit = min(1000, max(1, (int) env('IMPORT_BATCH', 500)));
            $items = [];
            $skipped = 0;
            $bytes = 0;
            while ($offset < $row->size_bytes && count($items) + $skipped < $limit) {
                // fgets читает максимум length−1. Оставляем место под BOM, CRLF и байт переполнения.
                $raw = fgets($file, 16384 + 7);
                if ($raw === false) {
                    throw new RuntimeException();
                }
                $text = str_ends_with($raw, "\n") ? substr($raw, 0, str_ends_with($raw, "\r\n") ? -2 : -1) : $raw;
                if (!$offset && str_starts_with($text, "\u{feff}")) {
                    $text = substr($text, 3);
                }
                $error = match (true) {
                    strlen($text) > 16384 => 'too_long',
                    !preg_match('//u', $text) => 'encoding',
                    str_contains($text, "\0") => 'nul',
                    str_contains($text, "\u{feff}") => 'bom',
                    str_contains($text, "\r") => 'separator',
                    default => null,
                };
                if ($error) {
                    return $this->save($row, 'failed', $error, $line + 1);
                }
                // Даже частично прочитанная строка не должна сдвинуть позицию.
                if (!str_ends_with($raw, "\n") && $offset + strlen($raw) !== $row->size_bytes) {
                    throw new RuntimeException();
                }
                if ($bytes + strlen($text) > 4194304) {
                    break;
                }
                $offset += strlen($raw);
                $line++;
                if (preg_match('/^\s*$/uD', $text)) {
                    $skipped++;
                } else {
                    $bytes += strlen($text);
                    $items[] = ['import_id'=>$row->id, 'line_number'=>$line, 'content'=>$text];
                }
            }
        } finally {
            fclose($file);
        }

        // Строки и позицию фиксируем вместе. Иначе после сбоя повтор пропустит
        // ещё не записанные строки или попытается вставить уже сохранённые.
        if ($items) {
            DB::table('prompts')->insert($items);
        }
        $row->byte_offset = $offset;
        $row->imported_count += count($items);
        $row->skipped_count += $skipped;
        if ($offset === $row->size_bytes) {
            return $row->imported_count ? $this->save($row, 'ready') : $this->save($row, 'failed', 'empty');
        }
        return $this->save($row, 'processing', delay: $yield ? 0 : 75);
    }

    /** Срок публикации в секундах отсчитываем от конца пачки. */
    private function save(object $row, string $status, ?string $error = null, ?int $line = null, int $delay = 0): object
    {
        return DB::selectOne(<<<'SQL'
            UPDATE prompt_imports SET status=?, error_code=?, error_line=?, failures=0,
                byte_offset=?, imported_count=?, skipped_count=?, updated_at=clock_timestamp(),
                next_dispatch_at=clock_timestamp()+make_interval(secs => ?)
            WHERE id=? RETURNING *
            SQL, [$status, $error, $line, $row->byte_offset, $row->imported_count, $row->skipped_count, $delay, $row->id]);
    }
}
