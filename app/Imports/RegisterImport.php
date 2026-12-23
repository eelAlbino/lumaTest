<?php

namespace App\Imports;

use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OutOfBoundsException;

/** Одна точка регистрации для обоих интерфейсов. */
final class RegisterImport
{
    public const KEY = '^[A-Za-z0-9._-]{1,128}$';

    /** @return array{object,bool} Строка импорта и признак первой регистрации. */
    public function __invoke(string $project, string $key, string $source, bool $cli = false): array
    {
        if (!preg_match('/'.self::KEY.'/D', $key)) {
            throw new InvalidArgumentException();
        }
        if (!filter_var($project, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])
            || !DB::table('projects')->where('id', $project)->exists()) {
            throw new OutOfBoundsException();
        }

        return ImportFiles::locked(LOCK_SH, function ($dir) use ($project, $key, $source, $cli) {
            [$path, $size, $hash] = ImportFiles::copy($source, $dir);
            // При потере связи исход commit неизвестен. Копию оставляем для сверки уборщиком.
            $row = DB::selectOne(<<<'SQL'
                INSERT INTO prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,next_dispatch_at)
                VALUES (?,?,?,?,?,now() + make_interval(secs => ?))
                ON CONFLICT (project_id,idempotency_key) DO NOTHING RETURNING *
                SQL, [$project, $key, $path, $size, $hash, $cli ? 75 : 0]);
            if ($row) {
                return [$row, true];
            }
            @unlink($path);
            // Новая команда READ COMMITTED видит победителя гонки.
            $row = DB::table('prompt_imports')->where('project_id', $project)->where('idempotency_key', $key)->first();
            if ($row->sha256 !== $hash) {
                throw new DomainException();
            }
            return [$row, false];
        });
    }
}
