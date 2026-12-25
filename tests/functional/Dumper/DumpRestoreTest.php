<?php

declare(strict_types=1);

namespace Smile\GdprDump\Tests\Functional\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Smile\GdprDump\Config\Compiler\CompilerInterface;
use Smile\GdprDump\Config\Config;
use Smile\GdprDump\Dumper\MysqlDumper;
use Smile\GdprDump\Tests\Functional\DumpTestCase;

final class DumpRestoreTest extends DumpTestCase
{
    /**
     * @inheritdoc
     */
    protected function tearDown(): void
    {
        $this->getConnection()->executeStatement('DROP VIEW IF EXISTS `active_customers`');
        $this->getConnection()->executeStatement('DROP FUNCTION IF EXISTS `answer`');

        parent::tearDown();
    }

    /**
     * Assert that the restored dump contains only the tables and rows selected by the configuration.
     *
     * @param array<string, mixed> $config
     * @param array<string, int[]> $expected
     */
    #[DataProvider('dataProviderSelectedRows')]
    public function testSelectedRows(array $config, array $expected): void
    {
        $this->restoreDump($this->createDump($config));
        $this->assertDatabaseIds($expected);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, int[]>}>
     */
    public static function dataProviderSelectedRows(): array
    {
        $all = [
            'addresses' => range(1, 9),
            'config' => range(1, 3),
            'customers' => range(1, 5),
            'stores' => range(1, 3),
        ];

        return [
            'whitelist' => [
                ['tables_whitelist' => ['stores', 'cust*', 'not_exists']],
                ['customers' => $all['customers'], 'stores' => $all['stores']],
            ],
            'blacklist' => [
                ['tables_blacklist' => ['conf*', 'not_exists']],
                array_diff_key($all, ['config' => true]),
            ],
            'whitelist and blacklist' => [
                ['tables_whitelist' => ['c*'], 'tables_blacklist' => ['config']],
                ['customers' => $all['customers']],
            ],
            'truncate' => [
                ['tables' => ['config' => ['truncate' => true]]],
                ['config' => []] + $all,
            ],
            'truncate propagated to dependent tables' => [
                ['tables' => ['customers' => ['truncate' => true]]],
                ['customers' => [], 'addresses' => []] + $all,
            ],
            'where propagated to dependent tables' => [
                ['tables' => ['stores' => ['where' => 'store_id = 1']]],
                ['addresses' => range(1, 6), 'config' => [1], 'customers' => [1, 2, 3], 'stores' => [1]],
            ],
            'where with an ignored foreign key' => [
                [
                    'tables' => ['stores' => ['where' => 'store_id = 1']],
                    'filter_propagation' => ['ignored_foreign_keys' => ['config_ibfk_1']],
                ],
                ['addresses' => range(1, 6), 'config' => [1, 2, 3], 'customers' => [1, 2, 3], 'stores' => [1]],
            ],
            'where without propagation' => [
                [
                    'tables' => ['stores' => ['where' => 'store_id = 1']],
                    'filter_propagation' => ['enabled' => false],
                ],
                ['stores' => [1]] + $all,
            ],
            'limit with sort order' => [
                ['tables' => ['customers' => ['limit' => 2, 'order_by' => 'customer_id desc']]],
                ['addresses' => [7, 8, 9], 'customers' => [4, 5]] + $all,
            ],
        ];
    }

    /**
     * Assert that a restored dump is identical to the source database, whatever the dump settings are.
     *
     * @param array<string, mixed> $settings
     * @param array<string, int> $occurrences Number of times each string must appear in the dump
     */
    #[DataProvider('dataProviderDumpSettings')]
    public function testDumpSettings(array $settings, array $occurrences): void
    {
        $source = $this->getDatabaseRows();
        $sql = $this->createDump(['dump' => $settings]);

        foreach ($occurrences as $string => $count) {
            $this->assertSame($count, substr_count($sql, $string), sprintf('Occurrences of "%s"', $string));
        }

        $this->restoreDump($sql);
        $this->assertSame($source, $this->getDatabaseRows());
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, int>}>
     */
    public static function dataProviderDumpSettings(): array
    {
        return [
            'default' => [
                [],
                [
                    'DROP TABLE IF EXISTS' => 4,
                    'CREATE TABLE' => 4,
                    'INSERT INTO `customers` VALUES' => 1,
                    'LOCK TABLES `customers` WRITE' => 1,
                    'DISABLE KEYS' => 4,
                    'SET autocommit=0' => 4,
                    'SET NAMES utf8 ' => 1,
                    'SET TIME_ZONE=\'+00:00\'' => 1,
                    '-- Date: ' => 1,
                    '-- Dumping data for table' => 4,
                ],
            ],
            'add_drop_table disabled' => [['add_drop_table' => false], ['DROP TABLE' => 0]],
            'add_locks disabled' => [['add_locks' => false], ['LOCK TABLES' => 0]],
            'complete_insert' => [
                ['complete_insert' => true],
                ['INSERT INTO `stores` (`store_id`, `code`, `parent_store_id`) VALUES' => 1],
            ],
            'default_character_set' => [['default_character_set' => 'utf8mb4'], ['SET NAMES utf8mb4 ' => 1]],
            'disable_keys disabled' => [['disable_keys' => false], ['DISABLE KEYS' => 0]],
            'extended_insert disabled' => [['extended_insert' => false], ['INSERT INTO `customers` VALUES' => 5]],
            'hex_blob' => [['hex_blob' => true], []],
            'insert_ignore' => [['insert_ignore' => true], ['IGNORE INTO `customers` VALUES' => 1]],
            'lock_tables' => [['lock_tables' => true, 'single_transaction' => false], []],
            'net_buffer_length' => [['net_buffer_length' => 1], ['INSERT INTO `customers` VALUES' => 5]],
            'no_autocommit disabled' => [['no_autocommit' => false], ['autocommit' => 0]],
            'skip_comments' => [['skip_comments' => true], ['-- ' => 0]],
            'skip_dump_date' => [['skip_dump_date' => true], ['-- Date: ' => 0, '-- Dump completed' => 1]],
            'skip_tz_utc' => [['skip_tz_utc' => true], ['TIME_ZONE' => 0]],
        ];
    }

    /**
     * Assert that a dump without table definitions can be imported into existing tables.
     */
    public function testDataOnlyDump(): void
    {
        $source = $this->getDatabaseRows();
        $sql = $this->createDump(['dump' => ['no_create_info' => true]]);
        $this->assertStringNotContainsString('CREATE TABLE', $sql);
        $this->assertStringNotContainsString('DROP TABLE', $sql);

        $connection = $this->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');

        foreach ($this->getTables() as $table) {
            $connection->executeStatement('DELETE FROM ' . $connection->quoteIdentifier($table));
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        self::importSql($sql);
        $this->assertSame($source, $this->getDatabaseRows());
    }

    /**
     * Assert that a gzip dump can be decompressed and restored.
     */
    #[RequiresPhpExtension('zlib')]
    public function testGzipDump(): void
    {
        $source = $this->getDatabaseRows();
        $sql = gzdecode($this->createDump(['dump' => ['compress' => 'gzip']]));
        $this->assertIsString($sql);

        $this->restoreDump($sql);
        $this->assertSame($source, $this->getDatabaseRows());
    }

    /**
     * Assert that a bzip2 dump can be decompressed and restored.
     */
    #[RequiresPhpExtension('bz2')]
    public function testBzip2Dump(): void
    {
        $source = $this->getDatabaseRows();
        $sql = bzdecompress($this->createDump(['dump' => ['compress' => 'bzip2']]));
        $this->assertIsString($sql);

        $this->restoreDump($sql);
        $this->assertSame($source, $this->getDatabaseRows());
    }

    /**
     * Assert that the restored dump contains the converted values.
     */
    public function testConvertedRows(): void
    {
        $source = $this->getDatabaseRows();

        $sql = $this->createDump([
            'variables' => ['main_store_id' => 'select store_id from stores where code = "store1"'],
            'tables' => [
                'customers' => [
                    'skip_conversion_if' => '{{customer_id}} == 2',
                    'converters' => [
                        'email' => [
                            'converter' => 'prependText',
                            'condition' => '{{store_id}} == @main_store_id',
                            'parameters' => ['value' => 'test_'],
                        ],
                        'firstname' => ['converter' => 'setValue', 'parameters' => ['value' => 'O\'Neil \\ "é"']],
                        'lastname' => ['converter' => 'toUpper', 'disabled' => true],
                        'is_active' => ['converter' => 'setNull'],
                    ],
                ],
            ],
        ]);

        $expected = $source;
        foreach ($expected['customers'] as $index => $row) {
            if ($row['customer_id'] === 2) {
                continue;
            }

            $row['email'] = $row['store_id'] === 1 ? 'test_' . $row['email'] : $row['email'];
            $row['firstname'] = 'O\'Neil \\ "é"';
            $row['is_active'] = null;
            $expected['customers'][$index] = $row;
        }

        $this->restoreDump($sql);
        $this->assertSame($expected, $this->getDatabaseRows());
    }

    /**
     * Assert that views, triggers and routines are dumped according to the dump settings.
     *
     * @param array<string, mixed> $settings
     * @param array<string, bool> $expected Whether each pattern must match the dump
     */
    #[DataProvider('dataProviderSchemaObjects')]
    public function testSchemaObjects(array $settings, array $expected): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement('CREATE VIEW `active_customers` AS SELECT * FROM `customers`');
        $connection->executeStatement(
            'CREATE TRIGGER `lower_email` BEFORE INSERT ON `customers` FOR EACH ROW SET NEW.email = LOWER(NEW.email)'
        );
        $connection->executeStatement('CREATE FUNCTION `answer`() RETURNS INT DETERMINISTIC RETURN 42');

        $sql = $this->createDump(['dump' => $settings]);

        foreach ($expected as $pattern => $matches) {
            $this->assertSame($matches ? 1 : 0, preg_match($pattern, $sql), sprintf('Matches of "%s"', $pattern));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function dataProviderSchemaObjects(): array
    {
        $view = '/VIEW `active_customers` AS/i';
        $trigger = '/TRIGGER `?lower_email`? BEFORE INSERT/i';
        $function = '/FUNCTION `answer`\(\)/i';
        $definer = '/DEFINER=/i';
        $drop = '/DROP TRIGGER IF EXISTS `lower_email`/';

        return [
            'default' => [[], [$view => true, $trigger => true, $function => false, $definer => true, $drop => true]],
            'routines' => [['routines' => true], [$function => true]],
            'skip_triggers' => [['skip_triggers' => true], [$view => true, $trigger => false]],
            'add_drop_trigger disabled' => [['add_drop_trigger' => false], [$trigger => true, $drop => false]],
            'skip_definer' => [
                ['skip_definer' => true, 'routines' => true],
                [$view => true, $trigger => true, $function => true, $definer => false],
            ],
        ];
    }

    /**
     * Assert that no dump file is created when a converter targets an undefined column.
     */
    public function testErrorOnUndefinedColumn(): void
    {
        $converters = ['undefined' => ['converter' => 'setNull']];

        try {
            $this->createDump(['tables' => ['customers' => ['converters' => $converters]]]);
            $this->fail('The dump must not succeed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('undefined column "undefined"', $e->getMessage());
            $this->assertFileDoesNotExist($this->dumpFile);
        }
    }

    /**
     * Create a dump of the test database and return the contents of the dump file.
     *
     * @param array<string, mixed> $data
     */
    protected function createDump(array $data): string
    {
        $config = new Config(['database' => self::getConfig()->get('database')]);
        $config->merge($data);
        $config->merge(['dump' => ['output' => $this->dumpFile]]);

        /** @var CompilerInterface $compiler */
        $compiler = self::getContainer()->get('config.compiler');
        $compiler->compile($config);

        /** @var MysqlDumper $dumper */
        $dumper = self::getContainer()->get('dumper');
        $dumper->dump($config);

        $this->assertFileExists($this->dumpFile);

        return (string) file_get_contents($this->dumpFile);
    }
}
