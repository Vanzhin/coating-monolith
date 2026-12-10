<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261208000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: безопасный переход поездок на календарную дату без времени';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                problem_id UUID;
                old_trip_date BOOLEAN;
            BEGIN
                LOCK TABLE waybills_waybill, waybills_route_log IN ACCESS EXCLUSIVE MODE;

                SELECT atttypid <> 'date'::regtype INTO old_trip_date
                FROM pg_attribute
                WHERE attrelid = 'waybills_route_log'::regclass
                  AND attname = 'occurred_at'
                  AND NOT attisdropped;
                IF NOT old_trip_date THEN
                    RETURN;
                END IF;

                SELECT w.id INTO problem_id
                FROM waybills_waybill w
                WHERE w.locked AND (
                    EXISTS (
                        SELECT 1
                        FROM waybills_route_log r
                        WHERE r.vehicle_id = w.vehicle_id
                          AND r.draft_waybill_id IS NULL
                          AND split_part(r.occurred_at, '|', 1)::timestamptz >= split_part(w.period_from, '|', 1)::timestamptz
                          AND split_part(r.occurred_at, '|', 1)::timestamptz <= split_part(w.period_to, '|', 1)::timestamptz
                          AND (SUBSTRING(r.occurred_at FROM 1 FOR 10) < SUBSTRING(w.period_from FROM 1 FOR 10)
                               OR SUBSTRING(r.occurred_at FROM 1 FOR 10) > SUBSTRING(w.period_to FROM 1 FOR 10))
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM waybills_route_log r
                        WHERE r.vehicle_id = w.vehicle_id
                          AND r.draft_waybill_id IS NULL
                          AND SUBSTRING(r.occurred_at FROM 1 FOR 10) >= SUBSTRING(w.period_from FROM 1 FOR 10)
                          AND SUBSTRING(r.occurred_at FROM 1 FOR 10) <= SUBSTRING(w.period_to FROM 1 FOR 10)
                          AND (split_part(r.occurred_at, '|', 1)::timestamptz < split_part(w.period_from, '|', 1)::timestamptz
                               OR split_part(r.occurred_at, '|', 1)::timestamptz > split_part(w.period_to, '|', 1)::timestamptz)
                    )
                )
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Путевой лист % меняет состав поездок при переходе на календарные даты; требуется отдельный перенос истории', problem_id;
                END IF;

                SELECT w.id INTO problem_id
                FROM waybills_waybill w
                WHERE SUBSTRING(w.period_from FROM 1 FOR 10) > SUBSTRING(w.period_to FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Путевой лист % имеет противоречивые отображаемые границы периода', problem_id;
                END IF;

                SELECT trip.id INTO problem_id
                FROM waybills_route_log trip
                JOIN waybills_route_log predecessor ON predecessor.id = trip.previous_id
                WHERE SUBSTRING(predecessor.occurred_at FROM 1 FOR 10) > SUBSTRING(trip.occurred_at FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Поездка % оказывается раньше предшественника при сравнении календарных дат', problem_id;
                END IF;

                SELECT r.id INTO problem_id
                FROM waybills_route_log r
                JOIN waybills_waybill w ON w.id = r.draft_waybill_id
                WHERE SUBSTRING(r.occurred_at FROM 1 FOR 10) < SUBSTRING(w.period_from FROM 1 FOR 10)
                   OR SUBSTRING(r.occurred_at FROM 1 FOR 10) > SUBSTRING(w.period_to FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Поездка % выходит за отображаемые границы периода путевого листа', problem_id;
                END IF;

                SELECT w.id INTO problem_id
                FROM waybills_waybill w
                CROSS JOIN LATERAL jsonb_array_elements(w.absences) AS absence(value)
                WHERE SUBSTRING(absence.value->>'from' FROM 1 FOR 10) > SUBSTRING(absence.value->>'to' FROM 1 FOR 10)
                   OR SUBSTRING(absence.value->>'from' FROM 1 FOR 10) < SUBSTRING(w.period_from FROM 1 FOR 10)
                   OR SUBSTRING(absence.value->>'to' FROM 1 FOR 10) > SUBSTRING(w.period_to FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Путевой лист % содержит период без поездок, недопустимый по отображаемым датам', problem_id;
                END IF;

                SELECT w.id INTO problem_id
                FROM waybills_waybill w
                CROSS JOIN LATERAL jsonb_array_elements(w.absences) WITH ORDINALITY AS first_absence(value, position)
                CROSS JOIN LATERAL jsonb_array_elements(w.absences) WITH ORDINALITY AS second_absence(value, position)
                WHERE first_absence.position < second_absence.position
                  AND SUBSTRING(first_absence.value->>'from' FROM 1 FOR 10) <= SUBSTRING(second_absence.value->>'to' FROM 1 FOR 10)
                  AND SUBSTRING(second_absence.value->>'from' FROM 1 FOR 10) <= SUBSTRING(first_absence.value->>'to' FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Путевой лист % содержит пересекающиеся по отображаемым датам периоды без поездок', problem_id;
                END IF;

                SELECT r.id INTO problem_id
                FROM waybills_waybill w
                JOIN waybills_route_log r ON r.vehicle_id = w.vehicle_id
                    AND ((w.locked AND r.draft_waybill_id IS NULL
                          AND split_part(r.occurred_at, '|', 1)::timestamptz >= split_part(w.period_from, '|', 1)::timestamptz
                          AND split_part(r.occurred_at, '|', 1)::timestamptz <= split_part(w.period_to, '|', 1)::timestamptz)
                         OR (NOT w.locked AND r.draft_waybill_id = w.id))
                CROSS JOIN LATERAL jsonb_array_elements(w.absences) AS absence(value)
                WHERE SUBSTRING(r.occurred_at FROM 1 FOR 10) >= SUBSTRING(absence.value->>'from' FROM 1 FOR 10)
                  AND SUBSTRING(r.occurred_at FROM 1 FOR 10) <= SUBSTRING(absence.value->>'to' FROM 1 FOR 10)
                LIMIT 1;
                IF problem_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Поездка % попадает в период без поездок при сравнении календарных дат', problem_id;
                END IF;

                ALTER TABLE waybills_route_log DROP CONSTRAINT IF EXISTS chk_waybills_route_log_exact_date;
                ALTER TABLE waybills_route_log
                    ALTER COLUMN occurred_at TYPE DATE USING SUBSTRING(occurred_at FROM 1 FOR 10)::DATE;
            END $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Время и исходная часовая зона поездок отброшены при переходе на календарную дату.');
    }
}
