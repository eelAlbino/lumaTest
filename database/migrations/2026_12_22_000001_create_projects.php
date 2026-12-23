<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Общий словарь проекта. Частичные индексы задают верхнюю границу, наличие обеспечивает создание. */
return new class extends Migration
{
    /** Составная ссылка не даёт обойти изоляцию словаря подменой проекта. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE projects (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE project_brands (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id bigint NOT NULL REFERENCES projects,
                role text NOT NULL CHECK (role IN ('brand', 'competitor')),
                domain text CHECK (domain ~ '[^[:space:]]'),
                CHECK (role <> 'brand' OR domain IS NOT NULL),
                UNIQUE (project_id, domain),
                UNIQUE (project_id, id)
            );
            CREATE UNIQUE INDEX one_brand ON project_brands (project_id) WHERE role = 'brand';

            CREATE TABLE brand_names (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id bigint NOT NULL,
                brand_id bigint NOT NULL,
                display_name text NOT NULL CHECK (display_name ~ '[^[:space:]]'),
                name_key text NOT NULL CHECK (name_key ~ '[^[:space:]]'),
                is_primary boolean NOT NULL,
                FOREIGN KEY (project_id, brand_id) REFERENCES project_brands (project_id, id),
                UNIQUE (project_id, name_key)
            );
            CREATE UNIQUE INDEX one_primary ON brand_names (brand_id) WHERE is_primary;
        SQL);
    }

    /** Сначала удаляем зависимые таблицы, без каскада на другие модули. */
    public function down(): void
    {
        DB::statement('DROP TABLE brand_names, project_brands, projects');
    }
};
