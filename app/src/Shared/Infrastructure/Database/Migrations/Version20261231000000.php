<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261231000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: текущая точка автомобиля как ссылка на справочник';
    }

    public function up(Schema $schema): void
    {
        // Вся проверка и перенос выполняются одной транзакционной операцией.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                has_initial BOOLEAN;
                has_current BOOLEAN;
                has_reference BOOLEAN;
                problem UUID;
                problem_vehicle UUID;
                sheet_count BIGINT;
                sheet RECORD;
                trip_ids UUID[];
                first_id UUID;
                first_previous UUID;
                first_count INTEGER;
                visited INTEGER;
            BEGIN
                LOCK TABLE waybills_vehicle, waybills_waybill, waybills_route_log, waybills_location IN SHARE ROW EXCLUSIVE MODE;

                SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_vehicle'::regclass AND attname = 'initial_location' AND NOT attisdropped),
                       EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_vehicle'::regclass AND attname = 'current_location' AND NOT attisdropped),
                       EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_vehicle'::regclass AND attname = 'current_location_id' AND NOT attisdropped)
                INTO has_initial, has_current, has_reference;

                IF NOT has_initial AND NOT has_current AND has_reference THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM pg_attribute a
                        WHERE a.attrelid = 'waybills_vehicle'::regclass AND a.attname = 'current_location_id'
                          AND NOT a.attisdropped AND a.attnotnull AND a.atttypid = 'uuid'::regtype
                          AND EXISTS (
                              SELECT 1 FROM pg_constraint c WHERE c.conrelid = a.attrelid
                                AND c.confrelid = 'waybills_location'::regclass AND c.contype = 'f'
                                AND c.convalidated AND c.conkey = ARRAY[a.attnum]::smallint[]
                          )
                    ) THEN
                        RAISE EXCEPTION 'Некорректное состояние ссылки на текущую точку автомобиля';
                    END IF;
                    RETURN;
                END IF;
                IF NOT has_initial OR NOT has_current OR has_reference THEN
                    RAISE EXCEPTION 'Некорректное состояние колонок местоположения автомобиля';
                END IF;

                SELECT id INTO problem FROM waybills_vehicle
                WHERE jsonb_typeof(current_location->'id') IS DISTINCT FROM 'string'
                   OR current_location->>'id' !~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'У автомобиля % отсутствует корректный ID текущей точки', problem;
                END IF;

                SELECT v.id INTO problem FROM waybills_vehicle v
                LEFT JOIN waybills_location l ON l.id = (v.current_location->>'id')::uuid
                WHERE l.id IS NULL LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'Текущая точка автомобиля % отсутствует в справочнике', problem;
                END IF;

                SELECT r.vehicle_id, r.id, count(w.id)
                INTO problem_vehicle, problem, sheet_count
                FROM waybills_route_log r
                LEFT JOIN waybills_waybill w ON w.vehicle_id = r.vehicle_id AND w.locked
                  AND r.occurred_at >= substring(w.period_from FROM 1 FOR 10)::date
                  AND r.occurred_at <= substring(w.period_to FROM 1 FOR 10)::date
                WHERE r.previous_id IS NULL AND r.draft_waybill_id IS NULL
                GROUP BY r.vehicle_id, r.id
                HAVING count(w.id) <> 1
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'У автомобиля % корневая поездка % принадлежит % утверждённым листам', problem_vehicle, problem, sheet_count;
                END IF;

                -- Принадлежность поездок листу совпадает с WaybillRepository: автомобиль,
                -- утверждённая поездка и календарные дни периода, а не дата утверждения.
                FOR sheet IN SELECT id, vehicle_id, period_from, period_to, route_present
                             FROM waybills_waybill WHERE locked AND approved_departure IS NULL ORDER BY id
                LOOP
                    SELECT COALESCE(array_agg(id), ARRAY[]::uuid[]) INTO trip_ids
                    FROM waybills_route_log
                    WHERE vehicle_id = sheet.vehicle_id AND draft_waybill_id IS NULL
                      AND occurred_at >= substring(sheet.period_from FROM 1 FOR 10)::date
                      AND occurred_at <= substring(sheet.period_to FROM 1 FOR 10)::date;

                    IF cardinality(trip_ids) = 0 THEN
                        UPDATE waybills_waybill w SET approved_departure = v.initial_location
                        FROM waybills_vehicle v WHERE w.id = sheet.id AND v.id = w.vehicle_id;
                        CONTINUE;
                    END IF;
                    IF NOT sheet.route_present THEN
                        RAISE EXCEPTION 'У листа % без маршрута найдены поездки', sheet.id;
                    END IF;

                    SELECT r.id INTO problem FROM waybills_route_log r
                    JOIN waybills_waybill w ON w.vehicle_id = r.vehicle_id AND w.locked AND w.id <> sheet.id
                      AND r.occurred_at >= substring(w.period_from FROM 1 FOR 10)::date
                      AND r.occurred_at <= substring(w.period_to FROM 1 FOR 10)::date
                    WHERE r.id = ANY(trip_ids) LIMIT 1;
                    IF FOUND THEN
                        RAISE EXCEPTION 'Поездка % принадлежит нескольким утверждённым листам', problem;
                    END IF;

                    SELECT r.id INTO problem FROM waybills_route_log r
                    LEFT JOIN waybills_route_log p ON p.id = r.previous_id
                    WHERE r.id = ANY(trip_ids) AND r.previous_id IS NOT NULL
                      AND (p.id IS NULL OR p.vehicle_id <> r.vehicle_id OR p.draft_waybill_id IS NOT NULL OR p.occurred_at > r.occurred_at)
                    LIMIT 1;
                    IF FOUND THEN
                        RAISE EXCEPTION 'У поездки % некорректный предшественник', problem;
                    END IF;

                    SELECT previous_id INTO problem FROM waybills_route_log
                    WHERE id = ANY(trip_ids) AND previous_id IS NOT NULL
                    GROUP BY previous_id HAVING count(*) > 1 LIMIT 1;
                    IF FOUND THEN
                        RAISE EXCEPTION 'Маршрут листа % содержит разветвление', sheet.id;
                    END IF;

                    SELECT count(*), (array_agg(id))[1], (array_agg(previous_id))[1]
                    INTO first_count, first_id, first_previous
                    FROM waybills_route_log
                    WHERE id = ANY(trip_ids) AND (previous_id IS NULL OR NOT (previous_id = ANY(trip_ids)));
                    IF first_count <> 1 THEN
                        RAISE EXCEPTION 'Маршрут листа % содержит несколько начал или цикл', sheet.id;
                    END IF;

                    WITH RECURSIVE chain(id) AS (
                        SELECT first_id
                        UNION
                        SELECT r.id FROM waybills_route_log r JOIN chain c ON r.previous_id = c.id
                        WHERE r.id = ANY(trip_ids)
                    ) SELECT count(*) INTO visited FROM chain;
                    IF visited <> cardinality(trip_ids) THEN
                        RAISE EXCEPTION 'Маршрут листа % содержит разрыв или цикл', sheet.id;
                    END IF;

                    IF first_previous IS NULL THEN
                        UPDATE waybills_waybill w SET approved_departure = v.initial_location
                        FROM waybills_vehicle v WHERE w.id = sheet.id AND v.id = w.vehicle_id;
                    END IF;
                END LOOP;

                ALTER TABLE waybills_vehicle ADD COLUMN current_location_id UUID;
                UPDATE waybills_vehicle SET current_location_id = (current_location->>'id')::uuid;
                ALTER TABLE waybills_vehicle ALTER COLUMN current_location_id SET NOT NULL;
                ALTER TABLE waybills_vehicle ADD CONSTRAINT fk_waybills_vehicle_current_location
                    FOREIGN KEY (current_location_id) REFERENCES waybills_location (id);
                ALTER TABLE waybills_vehicle DROP COLUMN initial_location, DROP COLUMN current_location;
            END $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Исходные снимки местоположения автомобиля невозможно восстановить без потери данных.');
    }
}
