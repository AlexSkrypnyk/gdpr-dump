<?php

declare(strict_types=1);

namespace Smile\GdprDump\Tests\Functional\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Smile\GdprDump\Tests\Functional\TestCase;

final class BinaryTest extends TestCase
{
    /**
     * Assert that each binary boots the application and runs its default command.
     */
    #[DataProvider('dataProviderBinary')]
    public function testBinary(string $binary, string $expectedOutput): void
    {
        $command = [PHP_BINARY, self::getBasePath() . '/' . $binary, '--help'];
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);
        $output = implode(PHP_EOL, $output);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($expectedOutput, $output);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function dataProviderBinary(): array
    {
        return [
            'dump' => ['bin/gdpr-dump', 'Create an anonymized dump'],
            'compile' => ['bin/compile', 'Create the phar file'],
        ];
    }
}
