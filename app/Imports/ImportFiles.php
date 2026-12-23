<?php

namespace App\Imports;

use Illuminate\Support\Facades\DB;
use LengthException;
use RuntimeException;

/** Приватный каталог отдельный для каждой БД, включая luma_test. */
final class ImportFiles
{
    public const MAX = 104857600;

    /** Имя БД берём из конфигурации сервера. */
    public static function directory(): string
    {
        return '/imports/'.rawurlencode(DB::connection()->getDatabaseName());
    }

    /** Общая блокировка от начала копирования до commit исключает уборку ещё бесхозного файла. */
    public static function locked(int $mode, callable $action): mixed
    {
        $dir = self::directory();
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException();
        }
        $lock = fopen($dir.'/.lock', 'c');
        try {
            if (!flock($lock, $mode)) {
                throw new RuntimeException();
            }
            return $action($dir);
        } finally {
            fclose($lock);
        }
    }

    /** @return array{string,int,string} Закрытая копия, размер в байтах и SHA-256. */
    public static function copy(string $source, string $dir): array
    {
        $path = $dir.'/'.bin2hex(random_bytes(16));
        $input = fopen($source, 'rb');
        $output = fopen($path.'.part', 'xb');
        $hash = hash_init('sha256');
        $expected = fstat($input)['size'];
        $size = 0;
        try {
            try {
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk === '' && !feof($input))) {
                        throw new RuntimeException();
                    }
                    $size += strlen($chunk);
                    if ($size > self::MAX) {
                        throw new LengthException();
                    }
                    hash_update($hash, $chunk);
                    if (fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException();
                    }
                }
                if ($size !== $expected || !fflush($output) || !fsync($output)) {
                    throw new RuntimeException();
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            if (!rename($path.'.part', $path)) {
                throw new RuntimeException();
            }
            return [$path, $size, hash_final($hash)];
        } finally {
            @unlink($path.'.part');
        }
    }
}
