<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\BinLog;

use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\BinLog\BinLogSocketConnect;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Repository\RepositoryInterface;
use MySQLReplication\Socket\SocketInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Replays the server side of the connection phase: every packet must be read by the command it answers,
 * so that nothing is left on the wire when the binlog stream starts.
 */
final class BinLogSocketConnectTest extends TestCase
{
    private const OK = "\x00\x00\x00\x02\x00\x00\x00";
    // answers to SET @slave_uuid, COM_REGISTER_SLAVE and COM_BINLOG_DUMP
    private const COMMAND_RESPONSES = [self::OK, self::OK, self::OK];

    public function testCachingSha2FastAuthAsServerDefault(): void
    {
        $socket = $this->connect([
            $this->handshake('caching_sha2_password'),
            "\x01\x03", // AuthMoreData: fast_auth_success
            self::OK, // authentication OK
            ...self::COMMAND_RESPONSES,
        ]);

        self::assertSame('', $socket->remaining);
    }

    public function testCachingSha2FastAuthAfterAuthSwitch(): void
    {
        $socket = $this->connect([
            $this->handshake('mysql_native_password'),
            "\xfe" . "caching_sha2_password\x00" . str_repeat('s', 20) . "\x00", // AuthSwitchRequest
            "\x01\x03",
            self::OK,
            ...self::COMMAND_RESPONSES,
        ]);

        self::assertSame('', $socket->remaining);
    }

    public function testNativePasswordAfterAuthSwitch(): void
    {
        $socket = $this->connect([
            $this->handshake('caching_sha2_password'),
            "\xfe" . "mysql_native_password\x00" . str_repeat('s', 20) . "\x00",
            self::OK,
            ...self::COMMAND_RESPONSES,
        ]);

        self::assertSame('', $socket->remaining);
    }

    public function testNativePasswordWithoutSwitch(): void
    {
        $socket = $this->connect([
            $this->handshake('mysql_native_password'),
            self::OK,
            ...self::COMMAND_RESPONSES,
        ]);

        self::assertSame('', $socket->remaining);
    }

    #[DataProvider('heartbeatVariableProvider')]
    public function testHeartbeatVariableOfTheServerVersion(string $version, string $variable): void
    {
        $socket = $this->connect([
            $this->handshake('mysql_native_password'),
            self::OK,
            self::OK, // SET heartbeat period
            ...self::COMMAND_RESPONSES,
        ], $version, 2.0);

        self::assertSame('', $socket->remaining);
        self::assertStringContainsString('SET @' . $variable . ' = 2000000000', implode('', $socket->written));
    }

    public static function heartbeatVariableProvider(): array
    {
        return [
            'MySQL 8.0' => ['8.0.36', 'master_heartbeat_period'],
            'MySQL 8.4' => ['8.4.3MySQL Community Server - GPL', 'source_heartbeat_period'],
        ];
    }

    public function testCachingSha2FullAuthIsRefused(): void
    {
        $this->expectException(BinLogException::class);
        $this->expectExceptionMessage('full authentication required');

        $this->connect([
            $this->handshake('caching_sha2_password'),
            "\x01\x04", // AuthMoreData: perform_full_authentication
        ]);
    }

    /**
     * @param string[] $packets payloads the server sends, in order
     */
    private function connect(array $packets, string $version = '8.0.36', float $heartbeatPeriod = 0.0): object
    {
        $socket = new class(implode('', array_map(
            static fn (string $payload): string => substr(pack('V', strlen($payload)), 0, 3) . "\x00" . $payload,
            $packets
        ))) implements SocketInterface {
            /** @var string[] */
            public array $written = [];

            public function __construct(public string $remaining)
            {
            }

            public function connectToStream(string $host, int $port): void
            {
            }

            public function readFromSocket(int $length): string
            {
                if (strlen($this->remaining) < $length) {
                    throw new \LengthException('Read past the scripted server packets');
                }
                $data = substr($this->remaining, 0, $length);
                $this->remaining = substr($this->remaining, $length);

                return $data;
            }

            public function writeToSocket(string $data): void
            {
                $this->written[] = $data;
            }
        };

        $repository = $this->createMock(RepositoryInterface::class);
        $repository->method('getVersion')->willReturn($version);
        $repository->method('isCheckSum')->willReturn(false);

        $config = (new ConfigBuilder())
            ->withUser('replicator')
            ->withPassword('secret')
            ->withBinLogFileName('binlog.000001')
            ->withBinLogPosition('4')
            ->withHeartbeatPeriod($heartbeatPeriod)
            ->build();

        new BinLogSocketConnect($repository, $socket, new NullLogger(), $config);

        return $socket;
    }

    private function handshake(string $authPlugin): string
    {
        return "\x0a" . "8.0.36\x00"
            . pack('V', 1) // connection id
            . str_repeat('a', 8) . "\x00" // salt part 1, filler
            . "\xff\xff" . "\x21" . "\x02\x00" . "\xff\xff" // capabilities, charset, status, capabilities
            . chr(21) . str_repeat("\x00", 10) // salt length, reserved
            . str_repeat('b', 12) . "\x00" // salt part 2
            . $authPlugin . "\x00";
    }
}
