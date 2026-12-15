<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class ApprovedDepartureMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        self::assertSame('test_db', $this->connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->connection->getParams()['dbname'] ?? null);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE waybills_waybill (id UUID PRIMARY KEY, locked BOOLEAN NOT NULL, approved_base JSONB DEFAULT NULL)');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    public function test_adds_a_nullable_column_and_does_not_change_existing_sheets(): void
    {
        $locked = (string) Uuid::v7();
        $draft = (string) Uuid::v7();
        $this->connection->executeStatement("INSERT INTO waybills_waybill (id, locked, approved_base) VALUES (?, TRUE, '{\"country\":\"Россия\",\"city\":{\"name\":\"База\"},\"street\":\"\",\"house\":\"\"}'::jsonb)", [$locked]);
        $this->connection->executeStatement('INSERT INTO waybills_waybill (id, locked) VALUES (?, FALSE)', [$draft]);

        $this->apply();

        self::assertTrue($this->hasColumn());
        self::assertNull($this->connection->fetchOne('SELECT approved_departure FROM waybills_waybill WHERE id = ?', [$locked]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE locked = TRUE'));
        self::assertSame('База', $this->connection->fetchOne("SELECT approved_base->'city'->>'name' FROM waybills_waybill WHERE id = ?", [$locked]));

        // Повторный запуск ничего не меняет: миграция идемпотентна.
        $this->apply();
        self::assertTrue($this->hasColumn());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertNull($this->connection->fetchOne('SELECT approved_departure FROM waybills_waybill WHERE id = ?', [$draft]));
    }

    public function test_down_refuses_without_touching_the_schema_or_data(): void
    {
        $this->apply();
        $locked = (string) Uuid::v7();
        $departure = '{"country":"Россия","city":{"name":"Зафиксированная"},"street":"","house":"","enterprise":null,"latitude":null,"longitude":null,"id":"'.Uuid::v7().'"}';
        $this->connection->executeStatement('INSERT INTO waybills_waybill (id, locked, approved_departure) VALUES (?, TRUE, ?::jsonb)', [$locked, $departure]);
        $before = $this->connection->fetchAssociative('SELECT id, locked, approved_departure FROM waybills_waybill WHERE id = ?', [$locked]);
        $migration = new Version20261212000000($this->connection, new NullLogger());

        try {
            $migration->down(new Schema());
            self::fail('Откат должен быть запрещён как необратимый.');
        } catch (IrreversibleMigration) {
        }

        self::assertTrue($this->hasColumn());
        self::assertSame($before, $this->connection->fetchAssociative('SELECT id, locked, approved_departure FROM waybills_waybill WHERE id = ?', [$locked]));
    }

    private function apply(): void
    {
        /** @var class-string<AbstractMigration> $migrationClass */
        $migrationClass = Version20261212000000::class;
        $migration = new $migrationClass($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function hasColumn(): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('waybills_waybill') AND attname = 'approved_departure' AND NOT attisdropped",
        );
    }
}
