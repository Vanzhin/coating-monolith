<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Symfony\Component\Uid\Uuid;

final class Version20261230000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: адрес базы и направления водителя как ссылки на справочник';
    }

    public function up(Schema $schema): void
    {
        $columns = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT attname FROM pg_attribute
            WHERE attrelid = 'waybills_driver_profile'::regclass AND NOT attisdropped
              AND attname IN ('route_settings', 'base_location_id')
            SQL);
        $hasLegacySettings = in_array('route_settings', $columns, true);
        $hasBaseLocation = in_array('base_location_id', $columns, true);
        $locationColumns = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT attname FROM pg_attribute
            WHERE attrelid = 'waybills_location'::regclass AND NOT attisdropped
              AND attname IN ('owner_id', 'profile_id')
            SQL);
        $hasLocationOwner = in_array('owner_id', $locationColumns, true);
        $hasLocationProfile = in_array('profile_id', $locationColumns, true);
        $hasDestinations = null !== $this->connection->fetchOne("SELECT to_regclass('waybills_driver_destination')");
        if (!$hasLegacySettings) {
            if (!$hasBaseLocation || !$hasDestinations || !$hasLocationProfile || $hasLocationOwner) {
                throw new \RuntimeException('Некорректное состояние хранения адресов профилей.');
            }

            return;
        }
        if ($hasBaseLocation || $hasDestinations || $hasLocationProfile || !$hasLocationOwner) {
            throw new \RuntimeException('Новые поля адресов уже существуют: проверьте состояние переноса профилей.');
        }

        $profiles = $this->connection->fetchAllAssociative('SELECT id, owner_id, route_settings FROM waybills_driver_profile ORDER BY id');
        $profilesByOwner = [];
        foreach ($profiles as $profile) {
            $profilesByOwner[$profile['owner_id']] = (string) $profile['id'];
        }
        $locations = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, owner_id FROM waybills_location') as $location) {
            $profileId = $profilesByOwner[$location['owner_id']] ?? null;
            if (null === $profileId) {
                throw new \RuntimeException('У адреса '.$location['id'].' нет профиля владельца.');
            }
            $locations[(string) $location['id']] = $profileId;
        }
        $routes = [];
        foreach ($profiles as $profile) {
            $settings = json_decode((string) $profile['route_settings'], true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($settings) || !isset($settings['base'], $settings['destinations']) || !is_array($settings['base']) || !is_array($settings['destinations']) || !array_is_list($settings['destinations'])) {
                throw new \RuntimeException('Некорректные настройки маршрута профиля '.$profile['id'].'.');
            }
            $baseId = $this->locationId($settings['base'], $locations, (string) $profile['id']);
            $destinations = [];
            foreach ($settings['destinations'] as $destination) {
                if (!is_array($destination) || !isset($destination['location'], $destination['distance']) || !is_array($destination['location']) || !is_int($destination['distance']) || $destination['distance'] < 1 || $destination['distance'] > 2147483647) {
                    throw new \RuntimeException('Некорректное направление профиля '.$profile['id'].'.');
                }
                $destinations[] = [$this->locationId($destination['location'], $locations, (string) $profile['id']), $destination['distance']];
            }
            $routes[] = [(string) $profile['id'], $baseId, $destinations];
        }

        $this->addSql('ALTER TABLE waybills_location ADD COLUMN profile_id UUID DEFAULT NULL');
        $this->addSql('UPDATE waybills_location AS location SET profile_id = profile.id FROM waybills_driver_profile AS profile WHERE location.owner_id = profile.owner_id');
        $this->addSql('ALTER TABLE waybills_location ALTER COLUMN profile_id SET NOT NULL');
        $this->addSql('ALTER TABLE waybills_location ADD CONSTRAINT fk_waybills_location_profile FOREIGN KEY (profile_id) REFERENCES waybills_driver_profile (id)');
        $this->addSql('DROP INDEX IF EXISTS uniq_waybills_location_address');
        $this->addSql('DROP INDEX IF EXISTS idx_waybills_location_owner');
        $this->addSql('CREATE INDEX idx_waybills_location_profile ON waybills_location (profile_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_waybills_location_address ON waybills_location (
                waybills_location_address_hash(profile_id::text, country, city, city_type, street_type, street, house, enterprise, latitude, longitude)
            )
            SQL);
        $this->addSql('ALTER TABLE waybills_location DROP COLUMN owner_id');
        $this->addSql('ALTER TABLE waybills_driver_profile ADD COLUMN base_location_id UUID DEFAULT NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE waybills_driver_profile
            ADD CONSTRAINT fk_waybills_driver_profile_base_location
            FOREIGN KEY (base_location_id) REFERENCES waybills_location (id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE waybills_driver_destination (
                id UUID NOT NULL PRIMARY KEY,
                location_id UUID NOT NULL REFERENCES waybills_location (id),
                distance INTEGER NOT NULL CHECK (distance > 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_waybills_driver_destination_location ON waybills_driver_destination (location_id, id)');

        foreach ($routes as [$profileId, $baseId, $destinations]) {
            $this->addSql('UPDATE waybills_driver_profile SET base_location_id = ? WHERE id = ?', [$baseId, $profileId]);
            foreach ($destinations as [$locationId, $distance]) {
                $this->addSql('INSERT INTO waybills_driver_destination (id, location_id, distance) VALUES (?, ?, ?)', [(string) Uuid::v7(), $locationId, $distance]);
            }
        }
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = to_regclass('waybills_waybill') AND conname = 'chk_waybills_waybill_sealed') THEN
                    ALTER TABLE waybills_waybill DROP CONSTRAINT chk_waybills_waybill_sealed;
                    ALTER TABLE waybills_waybill ADD CONSTRAINT chk_waybills_waybill_sealed CHECK (
                        (NOT locked AND approved_driver IS NULL AND approved_base IS NULL
                            AND approved_vehicle_model IS NULL AND approved_registration_number IS NULL
                            AND approved_consumption_rate IS NULL)
                        OR (locked AND route_present AND odometer_end IS NOT NULL AND fuel IS NOT NULL AND fuel->>'remaining' IS NOT NULL
                            AND approved_driver IS NOT NULL
                            AND approved_vehicle_model IS NOT NULL AND approved_registration_number IS NOT NULL)
                    );
                END IF;
            END $$
            SQL);
        $this->addSql('ALTER TABLE waybills_driver_profile DROP COLUMN route_settings');
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Обратный перенос настроек маршрута требует восстановления адресных снимков.');
    }

    /** @param array<string, mixed> $location
     *  @param array<string, string> $locations */
    private function locationId(array $location, array $locations, string $profileId): string
    {
        $id = $location['id'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id) || !isset($locations[(string) Uuid::fromString($id)])) {
            throw new \RuntimeException('Адрес профиля '.$profileId.' отсутствует в справочнике.');
        }

        $id = (string) Uuid::fromString($id);
        if ($locations[$id] !== $profileId) {
            throw new \RuntimeException('Адрес профиля '.$profileId.' принадлежит другому профилю.');
        }

        return $id;
    }
}
