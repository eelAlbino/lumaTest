<?php

namespace App\Console\Commands;

use App\Parser\ParseAnswer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Локальное восстановление одного замера без повторной доставки. */
final class ParseAnswers extends Command
{
    protected $signature = 'answers:parse {run} {--force}';

    /** Курсор по ID не пропускает строки при изменении признака готовности. */
    public function handle(ParseAnswer $parser): int
    {
        $messages = require resource_path('parser.ru.php');
        $id = filter_var($this->argument('run'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $force = (bool) $this->option('force');
        $counts = ['parsed'=>0,'skipped'=>0,'failed'=>0,'stale'=>0];
        try {
            $project = $id ? DB::table('runs')->where('id',$id)->value('project_id') : null;
            if (!$project) {
                $this->error($messages['missing']);
                return 1;
            }
            $rows = DB::table('run_requests as q')->join('answers as a','a.run_request_id','=','q.id')
                ->where('q.run_id',$id)->select('a.*');
            if (!$force) {
                $rows->whereRaw('(a.parsed_at IS NULL OR a.parse_error IS NOT NULL)');
            }
            foreach ($rows->lazyById(50,'q.id','run_request_id') as $row) {
                $row->project_id = $project;
                $counts[$parser->process($row,$force)]++;
            }
        } catch (Throwable) {
            $this->error($messages['unavailable']);
            $counts['failed']++;
        }
        $this->line(vsprintf($messages['summary'],array_values($counts)));

        return $counts['failed'] || $counts['stale'] ? 1 : 0;
    }
}
