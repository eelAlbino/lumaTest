<?php

namespace App\Projects;

use Illuminate\Support\Facades\DB;

/** Единственный путь записи проекта и полного словаря. */
final class CreateProject
{
    /**
     * Вся запись атомарна. Возвращаем участников в порядке ввода с ID из PostgreSQL.
     * @param list<array{domain:?string,names:list<array{display_name:string,name_key:string}>}> $members Бренд идёт первым.
     * @return array{id:int,brand:array,competitors:list<array>}
     */
    public function __invoke(array $members): array
    {
        return DB::transaction(function () use ($members) {
            $id = DB::scalar('INSERT INTO projects DEFAULT VALUES RETURNING id');
            $rows = [];
            $saved = [];
            foreach ($members as $i => $member) {
                $brandId = DB::table('project_brands')->insertGetId([
                    'project_id' => $id,
                    'role' => $i === 0 ? 'brand' : 'competitor',
                    'domain' => $member['domain'],
                ]);
                foreach ($member['names'] as $index => $name) {
                    $rows[] = $name + ['project_id' => $id, 'brand_id' => $brandId, 'is_primary' => $index === 0];
                }
                $saved[] = [
                    'id' => $brandId,
                    'name' => $member['names'][0]['display_name'],
                    'domain' => $member['domain'],
                    'aliases' => array_slice(array_column($member['names'], 'display_name'), 1),
                ];
            }
            DB::table('brand_names')->insert($rows);

            return ['id' => $id, 'brand' => array_shift($saved), 'competitors' => $saved];
        });
    }
}
