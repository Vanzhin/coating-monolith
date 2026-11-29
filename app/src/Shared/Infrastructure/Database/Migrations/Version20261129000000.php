<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database\Migrations;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waybills: структурированное ФИО водителя в карточке и снимке путевого листа';
    }

    public function up(Schema $schema): void
    {
        $this->convertLegacyFullNames('waybills_driver_profile', 'driver_details');
        $this->convertLegacyFullNames('waybills_waybill', 'approved_driver');
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Исходное написание частей ФИО после структурирования может быть неоднозначным.');
    }

    private function convertLegacyFullNames(string $table, string $column): void
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, {$column}->>'fullName' AS full_name FROM {$table} WHERE jsonb_typeof({$column}->'fullName') = 'string' ORDER BY id",
        );

        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $parts = preg_split('/\s+/u', trim((string) $row['full_name']));
            if (false === $parts || !in_array(count($parts), [2, 3], true)) {
                throw new \RuntimeException("Не удалось преобразовать ФИО водителя в {$table} для записи {$id}: ожидались фамилия, имя и необязательное отчество.");
            }

            try {
                $fullName = FullName::of($parts[0], $parts[1], $parts[2] ?? null);
            } catch (AppException $exception) {
                throw new \RuntimeException("Не удалось преобразовать ФИО водителя в {$table} для записи {$id}: {$exception->getMessage()}", previous: $exception);
            }

            $this->addSql(
                "UPDATE {$table} SET {$column} = jsonb_set({$column}, '{fullName}', CAST(:fullName AS JSONB)) WHERE id = :id AND jsonb_typeof({$column}->'fullName') = 'string'",
                ['fullName' => json_encode($fullName->jsonSerialize(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'id' => $id],
            );
        }
    }
}
