<?php

namespace App\Imports;

use Illuminate\Contracts\Queue\ShouldQueue;

/** Повторная доставка безопасна, позиция в Redis не хранится. */
final class ProcessImport implements ShouldQueue
{
    /** В очереди только идентификатор. */
    public function __construct(public int $id) {}

    /** После 25 пачек возвращаем очередь другим импортам. */
    public function handle(): void
    {
        $batch = new ImportBatch();
        for ($i = 1; $i <= 25; $i++) {
            $row = $batch->advance($this->id, $i === 25);
            if ($row?->status !== 'processing' || $row->failures) {
                return;
            }
        }
    }
}
