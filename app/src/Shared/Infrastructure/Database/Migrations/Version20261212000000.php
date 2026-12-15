<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261212000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: зафиксированное отправление первой поездки утверждённого листа';
    }

    public function up(Schema $schema): void
    {
        // Поле необязательное: у листов, утверждённых до появления поля, отправление
        // по-прежнему выводится из предыдущей утверждённой поездки, поэтому история
        // не меняется и не требует заполнения задним числом.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF to_regclass('waybills_waybill') IS NULL THEN
                    RETURN;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_attribute
                    WHERE attrelid = to_regclass('waybills_waybill')
                      AND attname = 'approved_departure'
                      AND NOT attisdropped
                ) THEN
                    RETURN;
                END IF;

                ALTER TABLE waybills_waybill ADD COLUMN approved_departure JSONB;
            END $$;
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Удаление колонки уничтожит зафиксированное отправление уже утверждённых
        // листов и изменит их историю. Откат этой миграции не поддерживается.
        throw new IrreversibleMigration('Нельзя удалить зафиксированное отправление утверждённых путевых листов.');
    }
}
