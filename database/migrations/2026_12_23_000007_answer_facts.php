<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Старые ответы остаются доступными для пакетного разбора. */
return new class extends Migration
{
    /** Составная ссылка проверяет вариант, триггер сверяет участника с проектом ответа. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE answers ADD parser_version integer CHECK(parser_version>0),
                ADD parsed_at timestamptz, ADD parse_error text CHECK(parse_error='parse_failed'),
                ADD parse_attempt_version integer CHECK(parse_attempt_version>0),
                ADD CHECK ((parser_version IS NULL) = (parsed_at IS NULL));
            CREATE INDEX requests_run_cursor ON run_requests(run_id,id);
            ALTER TABLE brand_names ADD CONSTRAINT variant_owner UNIQUE(brand_id,id);
            CREATE TABLE answer_mentions (
                run_request_id bigint REFERENCES answers ON DELETE CASCADE,
                brand_id bigint REFERENCES project_brands,
                brand_name_id bigint, host text,
                PRIMARY KEY(run_request_id,brand_id),
                FOREIGN KEY(brand_id,brand_name_id) REFERENCES brand_names(brand_id,id),
                CHECK(brand_name_id IS NOT NULL OR host IS NOT NULL)
            );
            CREATE TABLE answer_sources (
                run_request_id bigint REFERENCES answers ON DELETE CASCADE,
                url text NOT NULL,
                url_hash bytea,
                host text NOT NULL, brand_id bigint REFERENCES project_brands,
                origin text NOT NULL CHECK(origin IN ('text','metadata','both')),
                PRIMARY KEY(run_request_id,url_hash)
            );
            CREATE FUNCTION check_answer_project() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME='answer_sources' THEN
                    NEW.url_hash := sha256(convert_to(NEW.url,'UTF8'));
                END IF;
                IF NEW.brand_id IS NOT NULL AND NOT EXISTS (
                    SELECT FROM run_requests q JOIN runs r ON r.id=q.run_id
                    JOIN project_brands b ON b.project_id=r.project_id
                    WHERE q.id=NEW.run_request_id AND b.id=NEW.brand_id
                ) THEN
                    RAISE EXCEPTION 'answer_project' USING ERRCODE='23503';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER mention_project BEFORE INSERT OR UPDATE ON answer_mentions
                FOR EACH ROW EXECUTE FUNCTION check_answer_project();
            CREATE TRIGGER source_project BEFORE INSERT OR UPDATE ON answer_sources
                FOR EACH ROW EXECUTE FUNCTION check_answer_project();
            SQL);
    }

    /** Исходные ответы, журнал и бюджет сохраняются. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE answer_sources, answer_mentions;
            DROP FUNCTION check_answer_project();
            ALTER TABLE brand_names DROP CONSTRAINT variant_owner;
            DROP INDEX requests_run_cursor;
            ALTER TABLE answers DROP parser_version, DROP parsed_at, DROP parse_error, DROP parse_attempt_version;
            SQL);
    }
};
