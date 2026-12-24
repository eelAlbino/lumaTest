<?php

namespace App\Projects;

use Illuminate\Support\Facades\DB;

/** Чтение каждой страницы или словаря из одного снимка PostgreSQL. */
final class ReadProjects
{
    /** @return array{data:list<object>,meta:array{page:int,per_page:int,has_more:bool}} */
    public function page(int $page, int $size): array
    {
        // Дополнительная строка заменяет подсчёт всех проектов.
        $rows = DB::table('project_brands as b')
            ->join('brand_names as n', 'n.brand_id', '=', 'b.id')
            ->where('b.role', 'brand')->where('n.is_primary', true)
            ->orderByDesc('b.project_id')->offset(($page - 1) * $size)->limit($size + 1)
            ->get(['b.project_id as id', 'n.display_name as name', 'b.domain']);

        return [
            'data' => $rows->take($size)->all(),
            'meta' => ['page' => $page, 'per_page' => $size, 'has_more' => $rows->count() > $size],
        ];
    }

    /** @return array{id:int,brand:array,competitors:list<array>}|null null означает отсутствие проекта. */
    public function find(int $id): ?array
    {
        // CreateProject вставляет участников и их имена в порядке ввода.
        $rows = DB::table('project_brands as b')
            ->join('brand_names as n', 'n.brand_id', '=', 'b.id')
            ->where('b.project_id', $id)->orderBy('b.id')->orderBy('n.id')
            ->get(['b.id', 'b.role', 'b.domain', 'n.display_name', 'n.is_primary']);

        $brand = null;
        $competitors = [];
        foreach ($rows->groupBy('id') as $names) {
            $primary = $names->firstWhere('is_primary', true);
            $member = [
                'id' => $primary->id,
                'name' => $primary->display_name,
                'domain' => $primary->domain,
                'aliases' => $names->where('is_primary', false)->pluck('display_name')->all(),
            ];
            if ($primary->role === 'brand') {
                $brand = $member;
            } else {
                $competitors[] = $member;
            }
        }

        return $brand === null ? null : ['id' => $id, 'brand' => $brand, 'competitors' => $competitors];
    }
}
