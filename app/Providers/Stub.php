<?php

namespace App\Providers;

use Closure;
use Illuminate\Support\Facades\DB;

/** Подмены случайности и времени существуют только внутри процесса. */
final class Stub implements Provider
{
    /** Функция выбора получает включительные границы, ожидание — миллисекунды. */
    public function __construct(private ?Closure $pick = null, private ?Closure $wait = null) {}

    /** Для demo номер физической строки однозначно задаёт шаблон версии v1. */
    public function send(object $input): Result
    {
        $data = require resource_path('stub-v1.php');
        $count = count($data['templates']);
        $index = ($input->line_number-1)%$count;
        if ($input->stub_mode==='random') {
            $pick = $this->pick ?? random_int(...);
            ($this->wait ?? fn($ms)=>usleep($ms*1000))($pick(100,500));
            $roll = $pick(1,100);
            if ($roll>90) {
                return $roll<=95 ? new Result('rate_limit',429,2) : new Result('server_error',500);
            }
            $index = $pick(0,$count-1);
        }
        $template = $data['templates'][$index];
        $values = $this->context($input->project_id);
        foreach ($values as $key=>$value) {
            if ($value===null && str_contains($template,$key)) {
                return new Result(messages:[$data['neutral']]);
            }
        }
        return new Result(messages:[strtr($template,array_filter($values,fn($value)=>$value!==null))]);
    }

    /** Не загружаем словарь целиком. Отсутствие алиаса или конкурента допустимо. */
    private function context(?int $project): array
    {
        $names = DB::table('project_brands as b')->join('brand_names as n','n.brand_id','=','b.id')
            ->where('b.project_id',$project)->where('b.role','brand')->orderBy('n.id');
        $brand = (clone $names)->where('is_primary',true)->first();
        return [
            '{brand}'=>$brand->display_name ?? null,
            '{domain}'=>$brand->domain ?? null,
            '{alias}'=>(clone $names)->where('is_primary',false)->value('display_name'),
            '{competitor}'=>DB::table('project_brands as b')->join('brand_names as n','n.brand_id','=','b.id')
                ->where('b.project_id',$project)->where('b.role','competitor')->where('is_primary',true)
                ->orderBy('b.id')->value('display_name'),
        ];
    }
}
