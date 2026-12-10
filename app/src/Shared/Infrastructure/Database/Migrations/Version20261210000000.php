<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: текущая точка автомобиля по последней утверждённой поездке';
    }

    public function up(Schema $schema): void
    {
        // Перенос выполняется один раз: если колонка уже есть, повторный запуск ничего не меняет.
        // Ошибки в истории останавливают миграцию до записи значений — транзакция откатывается.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                problem_id UUID;
                problem_vehicle UUID;
                problem_count INT;
            BEGIN
                IF to_regclass('waybills_vehicle') IS NOT NULL AND EXISTS (
                    SELECT 1 FROM pg_attribute
                    WHERE attrelid = to_regclass('waybills_vehicle')
                      AND attname = 'current_location'
                      AND NOT attisdropped
                ) THEN
                    RETURN;
                END IF;

                LOCK TABLE waybills_vehicle, waybills_route_log IN SHARE ROW EXCLUSIVE MODE;

                ALTER TABLE waybills_vehicle ADD COLUMN current_location JSONB;

                SELECT r.id INTO problem_id
                FROM waybills_route_log r
                LEFT JOIN waybills_route_log p ON p.id = r.previous_id
                WHERE r.draft_waybill_id IS NULL AND r.previous_id IS NOT NULL
                  AND (p.id IS NULL OR p.draft_waybill_id IS NOT NULL OR p.vehicle_id <> r.vehicle_id)
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'Текущую точку нельзя перенести: утверждённая поездка % ссылается на неутверждённую, отсутствующую или чужую', problem_id;
                END IF;

                SELECT r.vehicle_id, COUNT(*)
                INTO problem_vehicle, problem_count
                FROM waybills_route_log r
                WHERE r.draft_waybill_id IS NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM waybills_route_log n
                      WHERE n.draft_waybill_id IS NULL AND n.vehicle_id = r.vehicle_id AND n.previous_id = r.id
                  )
                GROUP BY r.vehicle_id
                HAVING COUNT(*) <> 1
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'Текущую точку нельзя перенести: у автомобиля % найдено % последних утверждённых поездок', problem_vehicle, problem_count;
                END IF;

                FOR problem_vehicle IN
                    WITH RECURSIVE chain AS (
                        SELECT r.id, r.vehicle_id, r.previous_id
                        FROM waybills_route_log r
                        WHERE r.draft_waybill_id IS NULL
                          AND NOT EXISTS (
                              SELECT 1 FROM waybills_route_log n
                              WHERE n.draft_waybill_id IS NULL AND n.vehicle_id = r.vehicle_id AND n.previous_id = r.id
                          )
                        UNION ALL
                        SELECT p.id, p.vehicle_id, p.previous_id
                        FROM waybills_route_log p
                        JOIN chain c ON p.id = c.previous_id
                        WHERE p.draft_waybill_id IS NULL
                    ),
                    approved AS (
                        SELECT vehicle_id, COUNT(*) AS total
                        FROM waybills_route_log
                        WHERE draft_waybill_id IS NULL
                        GROUP BY vehicle_id
                    ),
                    walked AS (
                        SELECT vehicle_id, COUNT(*) AS total
                        FROM chain
                        GROUP BY vehicle_id
                    )
                    SELECT a.vehicle_id
                    FROM approved a
                    LEFT JOIN walked w ON w.vehicle_id = a.vehicle_id
                    WHERE COALESCE(w.total, 0) <> a.total
                LOOP
                    RAISE EXCEPTION 'Текущую точку нельзя перенести: цепочка поездок автомобиля % не покрывает все утверждённые поездки', problem_vehicle;
                END LOOP;

                UPDATE waybills_vehicle v
                SET current_location = COALESCE(t.location, v.initial_location)
                FROM (
                    SELECT r.vehicle_id, r.location
                    FROM waybills_route_log r
                    WHERE r.draft_waybill_id IS NULL
                      AND NOT EXISTS (
                          SELECT 1 FROM waybills_route_log n
                          WHERE n.draft_waybill_id IS NULL AND n.vehicle_id = r.vehicle_id AND n.previous_id = r.id
                      )
                ) t
                WHERE t.vehicle_id = v.id;

                UPDATE waybills_vehicle SET current_location = initial_location WHERE current_location IS NULL;
            END $$;
            SQL);
        $this->addSql('ALTER TABLE waybills_vehicle ALTER COLUMN current_location SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE waybills_vehicle DROP COLUMN IF EXISTS current_location');
    }
}
