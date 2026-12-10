<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: nullable-тип автомобиля в карточке и снимке путевого листа';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE waybills_vehicle ADD COLUMN IF NOT EXISTS vehicle_type VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE waybills_waybill ADD COLUMN IF NOT EXISTS approved_vehicle_type VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE waybills_vehicle DROP COLUMN IF EXISTS vehicle_type');
        $this->addSql('ALTER TABLE waybills_waybill DROP COLUMN IF EXISTS approved_vehicle_type');
    }
}
