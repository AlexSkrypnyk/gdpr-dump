<?php

declare(strict_types=1);

namespace Smile\GdprDump\Tests\Functional;

use Doctrine\DBAL\Connection;

abstract class DumpTestCase extends TestCase
{
    protected string $dumpFile;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        self::loadFixture();
        $this->dumpFile = self::getResource('var/dump.sql');
        $this->removeDumpFile();
    }

    /**
     * @inheritdoc
     */
    protected function tearDown(): void
    {
        $this->removeDumpFile();
    }

    /**
     * @inheritdoc
     */
    public static function tearDownAfterClass(): void
    {
        self::loadFixture();
    }

    /**
     * Import a dump into an empty database.
     */
    protected function restoreDump(string $sql): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');

        foreach ($this->getTables() as $table) {
            $connection->executeStatement('DROP TABLE ' . $connection->quoteIdentifier($table));
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        $this->assertSame([], $this->getTables());

        self::importSql($sql);
    }

    /**
     * Assert that the database contains only the specified tables and primary keys.
     *
     * @param array<string, int[]> $expected
     */
    protected function assertDatabaseIds(array $expected): void
    {
        $actual = array_map(
            fn (array $rows): array => array_map(fn (array $row): mixed => reset($row), $rows),
            $this->getDatabaseRows()
        );

        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    /**
     * Get the rows of all tables, sorted by primary key.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function getDatabaseRows(): array
    {
        $connection = $this->getConnection();
        $rows = [];

        foreach ($this->getTables() as $table) {
            $query = 'SELECT * FROM ' . $connection->quoteIdentifier($table) . ' ORDER BY 1';
            $rows[$table] = $connection->fetchAllAssociative($query);
        }

        return $rows;
    }

    /**
     * Get the database connection.
     */
    protected function getConnection(): Connection
    {
        return self::getDatabase()->getConnection();
    }

    /**
     * Get the names of the tables that currently exist, sorted alphabetically.
     *
     * @return string[]
     */
    protected function getTables(): array
    {
        $query = 'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES '
            . 'WHERE TABLE_TYPE=\'BASE TABLE\' AND TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME';

        return $this->getConnection()->fetchFirstColumn($query);
    }

    /**
     * Remove the dump file if it exists.
     */
    protected function removeDumpFile(): void
    {
        if (file_exists($this->dumpFile)) {
            unlink($this->dumpFile);
        }
    }
}
