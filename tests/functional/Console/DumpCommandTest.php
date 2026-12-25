<?php

declare(strict_types=1);

namespace Smile\GdprDump\Tests\Functional\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Smile\GdprDump\Tests\Functional\DumpTestCase;

final class DumpCommandTest extends DumpTestCase
{
    /**
     * Assert that the dump written to the standard output can be restored.
     *
     * @param string[] $files
     * @param array<string, int[]> $ids
     * @param string[] $emails
     */
    #[DataProvider('dataProviderDump')]
    public function testDump(array $files, array $ids, array $emails): void
    {
        [$status, $stdout, $stderr] = $this->runCommand($files);
        $this->assertSame('', $stderr);
        $this->assertSame(0, $status);

        $this->restoreDump($stdout);
        $this->assertDatabaseIds($ids);
        $this->assertSame($emails, array_column($this->getDatabaseRows()['customers'], 'email'));
    }

    /**
     * @return array<string, array{string[], array<string, int[]>, string[]}>
     */
    public static function dataProviderDump(): array
    {
        return [
            'single config file' => [
                ['test.yaml'],
                ['addresses' => range(3, 7), 'customers' => [2, 3, 4], 'stores' => [1, 2]],
                ['user2@test.org', 'test_user3@test.org', 'user4@test.org'],
            ],
            'multiple config files' => [
                ['test.yaml', 'override.yaml'],
                ['addresses' => range(3, 6), 'customers' => [2, 3], 'stores' => [1]],
                ['user2@test.org', 'test_user3@test.org'],
            ],
        ];
    }

    /**
     * Assert that the dry run mode does not output a dump.
     */
    public function testDryRun(): void
    {
        $this->assertSame([0, '', ''], $this->runCommand(['test.yaml'], ['--dry-run']));
    }

    /**
     * Assert that errors are written to the standard error output, and that no dump is created.
     *
     * @param string[] $files
     * @param string[] $options
     */
    #[DataProvider('dataProviderError')]
    public function testError(array $files, array $options, string $message): void
    {
        [$status, $stdout, $stderr] = $this->runCommand($files, $options);
        $this->assertSame(1, $status);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString($message, $stderr);
    }

    /**
     * @return array<string, array{string[], string[], string}>
     */
    public static function dataProviderError(): array
    {
        return [
            'config file not found' => [['not_exists.yaml'], [], 'not_exists.yaml'],
            'invalid config' => [['test.yaml', 'invalid.yaml'], [], 'not_exists'],
            'unknown database' => [['test.yaml'], ['--database=not_exists'], 'not_exists'],
            'empty option' => [['test.yaml'], ['--host='], 'Please provide a value for the option "host".'],
        ];
    }

    /**
     * Run the dump command and return the exit code, the standard output and the error output.
     *
     * @param string[] $files
     * @param string[] $options
     * @return array{int, string, string}
     */
    protected function runCommand(array $files, array $options = []): array
    {
        $paths = array_map(fn (string $file): string => self::getResource('config/templates/' . $file), $files);
        $command = array_values([PHP_BINARY, self::getBasePath() . '/bin/gdpr-dump', ...$paths, ...$options]);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Failed to run the dump command.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
