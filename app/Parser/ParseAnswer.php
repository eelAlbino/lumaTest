<?php

namespace App\Parser;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Один экземпляр на задание или команду. Храним только последний словарь. */
final class ParseAnswer
{
    private ?int $project = null;
    private AnswerParser $parser;

    /** Один запрос на словарь с основными именами и алиасами. */
    private function dictionary(int $project): AnswerParser
    {
        if ($project !== $this->project) {
            $rows = DB::select('SELECT b.id,b.domain,n.id AS variant,n.name_key,n.is_primary
                FROM project_brands b JOIN brand_names n ON n.brand_id=b.id WHERE b.project_id=?',[$project]);
            $this->parser = new AnswerParser(array_map(fn ($row) => [
                $row->id, $row->domain, $row->variant, $row->name_key, $row->is_primary,
            ], $rows));
            $this->project = $project;
        }

        return $this->parser;
    }

    /**
     * Генерация уже зафиксирована. Даже при сбое разбора исходный ответ доступен
     * для answers:parse, поэтому восстановление не требует нового вызова провайдера.
     */
    public function afterCommit(int $id): void
    {
        try {
            $row = DB::selectOne('SELECT a.*,r.project_id FROM answers a
                JOIN run_requests q ON q.id=a.run_request_id JOIN runs r ON r.id=q.run_id
                WHERE a.run_request_id=?',[$id]);
            if ($row) {
                $this->process($row);
            }
        } catch (Throwable) {
            logger()->error('parse_unavailable', ['run_request_id'=>$id]);
        }
    }

    /** Расчёт вне транзакции. Возвращает parsed, skipped, stale или failed. */
    public function process(object $row, bool $force = false): string
    {
        $id = $row->run_request_id;
        $version = AnswerParser::VERSION;
        try {
            $sources = json_decode($row->sources, true, flags: JSON_THROW_ON_ERROR);
            // Перенос запрещает совпадения и перенос контекста через границу сообщения.
            $messages = json_decode($row->messages, true, flags: JSON_THROW_ON_ERROR);
            $facts = $this->dictionary($row->project_id)->parse(implode("\n",$messages), array_column($sources,'url'));

            return DB::transaction(function () use ($id, $facts, $force, $version) {
                $answer = DB::table('answers')->where('run_request_id',$id);
                $current = (clone $answer)->lockForUpdate()->first();
                if (max($current->parser_version, $current->parse_attempt_version) > $version) {
                    return 'stale';
                }
                if (!$force && $current->parsed_at && !$current->parse_error) {
                    return 'skipped';
                }
                $this->replace($id, $facts);
                $answer->update(['parser_version'=>$version, 'parsed_at'=>DB::raw('clock_timestamp()'),
                    'parse_error'=>null, 'parse_attempt_version'=>$version]);

                return 'parsed';
            });
        } catch (Throwable) {
            // После отката не публикуем параметры SQL и не затираем более новую попытку.
            DB::update("UPDATE answers SET parse_error='parse_failed',parse_attempt_version=?
                WHERE run_request_id=? AND coalesce(parser_version,0)<=? AND coalesce(parse_attempt_version,0)<=?
                AND parsed_at IS NOT DISTINCT FROM ?::timestamptz",[$version,$id,$version,$version,$row->parsed_at]);
            logger()->warning('parse_failed', ['run_request_id'=>$id,'version'=>$version]);

            return 'failed';
        }
    }

    /** Только под блокировкой ответа. Коллизия разных URL прерывает транзакцию целиком. */
    private function replace(int $id, array $facts): void
    {
        DB::table('answer_mentions')->where('run_request_id',$id)->delete();
        DB::table('answer_sources')->where('run_request_id',$id)->delete();
        $mentions = [];
        foreach ($facts['mentions'] as $brand => $item) {
            $mentions[] = ['run_request_id'=>$id,'brand_id'=>$brand,'brand_name_id'=>$item['name'],'host'=>$item['host']];
        }
        DB::table('answer_mentions')->insert($mentions);
        foreach (array_chunk($facts['sources'], 500, true) as $chunk) {
            $sources = [];
            foreach ($chunk as $url => $item) {
                $sources[] = ['run_request_id'=>$id,'brand_id'=>$item['owner'],'url'=>$url,
                    'host'=>$item['host'],'origin'=>$item['origin']];
            }
            DB::table('answer_sources')->insert($sources);
        }
    }
}
