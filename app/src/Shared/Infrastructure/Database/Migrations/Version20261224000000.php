<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: отдельный тип улицы в справочнике точек';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE waybills_location IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM waybills_location WHERE char_length(owner_id) > 36 OR char_length(country) > 255 OR char_length(city) > 255 OR char_length(city_type) > 255 OR char_length(street) > 255 OR char_length(house) > 25 OR char_length(enterprise) > 255) THEN
                    RAISE EXCEPTION 'Существующая точка превышает допустимую длину поля: миграция остановлена';
                END IF;
            END $$
            SQL);
        $this->addSql('ALTER TABLE waybills_location ADD COLUMN IF NOT EXISTS street_type TEXT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM waybills_location WHERE street_type IS NOT NULL AND street_type NOT IN ('street', 'avenue', 'lane', 'passage', 'square', 'highway', 'boulevard', 'alley', 'tract')) THEN
                    RAISE EXCEPTION 'Неизвестный тип улицы: миграция остановлена';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'waybills_location'::regclass AND conname = 'chk_waybills_location_street_type') THEN
                    ALTER TABLE waybills_location ADD CONSTRAINT chk_waybills_location_street_type CHECK (street_type IN ('street', 'avenue', 'lane', 'passage', 'square', 'highway', 'boulevard', 'alley', 'tract'));
                END IF;
                IF EXISTS (
                    SELECT 1 FROM waybills_location
                    GROUP BY owner_id, country, city, COALESCE(city_type, ''), COALESCE(street_type, ''), street, house,
                             COALESCE(enterprise, ''), COALESCE(latitude, 999::double precision), COALESCE(longitude, 999::double precision)
                    HAVING COUNT(*) > 1
                ) THEN
                    RAISE EXCEPTION 'Конфликт уникальности адресов: миграция остановлена';
                END IF;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE waybills_location
                ALTER COLUMN owner_id TYPE VARCHAR(36),
                ALTER COLUMN country TYPE VARCHAR(255),
                ALTER COLUMN city TYPE VARCHAR(255),
                ALTER COLUMN city_type TYPE VARCHAR(255),
                ALTER COLUMN street TYPE VARCHAR(255),
                ALTER COLUMN house TYPE VARCHAR(25),
                ALTER COLUMN enterprise TYPE VARCHAR(255)
            SQL);
        // UTF-8 с длиной каждого текстового поля исключает неоднозначность разделителей.
        // Знаки нуля нормализованы: PostgreSQL считает +0 и -0 одинаковыми.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION waybills_location_address_hash(text, text, text, text, text, text, text, text, double precision, double precision)
            RETURNS bytea LANGUAGE SQL IMMUTABLE PARALLEL SAFE AS $function$
                SELECT pg_catalog.sha256(
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($1, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($1, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($2, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($2, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($3, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($3, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($4, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($4, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($5, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($5, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($6, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($6, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($7, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($7, ''), 'UTF8') ||
                    pg_catalog.int4send(pg_catalog.octet_length(pg_catalog.convert_to(COALESCE($8, ''), 'UTF8'))) || pg_catalog.convert_to(COALESCE($8, ''), 'UTF8') ||
                    pg_catalog.float8send(CASE WHEN COALESCE($9, 999::double precision) = 0 THEN 0::double precision ELSE COALESCE($9, 999::double precision) END) ||
                    pg_catalog.float8send(CASE WHEN COALESCE($10, 999::double precision) = 0 THEN 0::double precision ELSE COALESCE($10, 999::double precision) END)
                )
            $function$
            SQL);
        $this->addSql('DROP INDEX IF EXISTS uniq_waybills_location_address');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_waybills_location_address ON waybills_location (
                waybills_location_address_hash(owner_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM waybills_location WHERE street_type IS NOT NULL) THEN
                    RAISE EXCEPTION 'Откат потеряет типы улиц: миграция остановлена';
                END IF;
            END $$
            SQL);
        $this->addSql('DROP INDEX IF EXISTS uniq_waybills_location_address');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_waybills_location_address ON waybills_location (
                owner_id, country, city, COALESCE(city_type, ''), street, house,
                COALESCE(enterprise, ''), COALESCE(latitude, 999::double precision), COALESCE(longitude, 999::double precision)
            )
            SQL);
        $this->addSql('ALTER TABLE waybills_location DROP COLUMN IF EXISTS street_type');
        $this->addSql('DROP FUNCTION IF EXISTS waybills_location_address_hash(text, text, text, text, text, text, text, text, double precision, double precision)');
        $this->addSql(<<<'SQL'
            ALTER TABLE waybills_location
                ALTER COLUMN owner_id TYPE TEXT,
                ALTER COLUMN country TYPE TEXT,
                ALTER COLUMN city TYPE TEXT,
                ALTER COLUMN city_type TYPE TEXT,
                ALTER COLUMN street TYPE TEXT,
                ALTER COLUMN house TYPE TEXT,
                ALTER COLUMN enterprise TYPE TEXT
            SQL);
    }
}
