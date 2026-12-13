<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\BinLog;

use MySQLReplication\BinLog\BinLogServerInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BinLogServerInfoTest extends TestCase
{
    #[DataProvider('versionProvider')]
    public function testIsMySql84OrNewer(string $version, bool $expected): void
    {
        self::assertSame($expected, BinLogServerInfo::isMySql84OrNewer($version));
    }

    public static function versionProvider(): array
    {
        return [
            ['8.0.36', false],
            ['8.0.36MySQL Community Server - GPLx86_64Linux', false],
            ['8.3.0', false],
            ['8.4.0', true],
            ['8.4.3MySQL Community Server - GPLx86_64Linux', true],
            ['8.4.3-cloudsql', true],
            ['9.1.0', true],
            ['10.11.6-MariaDB', false],
            ['', false],
        ];
    }
}
