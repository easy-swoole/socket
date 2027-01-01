<?php


namespace EasySwoole\Socket\Tools;


use Swoole\Coroutine\Socket;

class Protocol
{
    public const HEADER_LENGTH = 4;
    public const MAX_PACKAGE_LENGTH = 1024 * 1024;

    public static function serverSettings(int $maxPackageLength = self::MAX_PACKAGE_LENGTH): array
    {
        self::assertMaxPackageLength($maxPackageLength);

        return [
            'open_length_check' => true,
            'package_length_type' => 'N',
            'package_length_offset' => 0,
            'package_body_offset' => self::HEADER_LENGTH,
            'package_max_length' => $maxPackageLength + self::HEADER_LENGTH,
        ];
    }

    public static function pack(string $data): string
    {
        return pack('N', strlen($data)).$data;
    }

    public static function packDataLength(string $head): int
    {
        if (strlen($head) !== self::HEADER_LENGTH) {
            throw new \InvalidArgumentException('package header must be exactly 4 bytes');
        }

        return unpack('N', $head)[1];
    }

    public static function unpack(string $data, ?int $maxPackageLength = null): string
    {
        if ($maxPackageLength !== null) {
            self::assertMaxPackageLength($maxPackageLength);
        }

        $length = strlen($data);
        if ($length < self::HEADER_LENGTH) {
            throw new \InvalidArgumentException('package data must contain a 4-byte header');
        }

        $expected = unpack('N', $data)[1];
        $actual = $length - self::HEADER_LENGTH;
        if ($actual !== $expected) {
            throw new \LengthException(sprintf(
                'package body length %d does not match declared length %d',
                $actual,
                $expected
            ));
        }

        if ($maxPackageLength !== null && $actual > $maxPackageLength) {
            throw new \LengthException(sprintf(
                'package length %d exceeds the configured maximum of %d bytes',
                $actual,
                $maxPackageLength
            ));
        }

        return substr($data, self::HEADER_LENGTH);
    }

    /** @internal */
    public static function assertMaxPackageLength(int $maxPackageLength): void
    {
        if ($maxPackageLength <= 0) {
            throw new \InvalidArgumentException('maximum package length must be greater than zero');
        }
    }

    /** @internal */
    public static function assertTimeout(float $timeout): void
    {
        if ($timeout !== -1.0 && (!is_finite($timeout) || $timeout <= 0)) {
            throw new \InvalidArgumentException('socket timeout must be greater than zero or -1');
        }
    }

    public static function socketReader(
        Socket $socket,
        float $timeout = 3.0,
        int $maxPackageLength = self::MAX_PACKAGE_LENGTH
    ): ?string
    {
        self::assertTimeout($timeout);
        self::assertMaxPackageLength($maxPackageLength);

        $deadline = $timeout === -1.0 ? null : hrtime(true) / 1_000_000_000 + $timeout;
        $header = $socket->recvAll(self::HEADER_LENGTH, $timeout);
        if ($header === '') {
            $socket->close();
            return null;
        }
        if ($header === false) {
            return null;
        }
        if (strlen($header) !== self::HEADER_LENGTH) {
            $socket->close();
            throw new \UnexpectedValueException('incomplete package header');
        }

        $bodyLength = self::packDataLength($header);
        if ($bodyLength > $maxPackageLength) {
            $socket->close();
            throw new \LengthException(sprintf(
                'package length %d exceeds the configured maximum of %d bytes',
                $bodyLength,
                $maxPackageLength
            ));
        }
        if ($bodyLength === 0) {
            return '';
        }

        $remainingTimeout = $deadline === null ? -1.0 : $deadline - hrtime(true) / 1_000_000_000;
        // The header has been consumed. A subsequent read cannot restart mid-frame.
        if ($deadline !== null && $remainingTimeout <= 0) {
            $socket->close();
            $socket->errCode = SWOOLE_ERROR_CO_TIMEDOUT;
            $socket->errMsg = 'socket read timed out before receiving package body';
            return null;
        }

        $data = $socket->recvAll($bodyLength, $remainingTimeout);
        if ($data === false) {
            $socket->close();
            return null;
        }
        if (strlen($data) !== $bodyLength) {
            $socket->close();
            throw new \UnexpectedValueException(sprintf(
                'incomplete package body: expected %d bytes, received %d',
                $bodyLength,
                strlen($data)
            ));
        }

        return $data;
    }

    public static function socketWriter(Socket $socket, string $rawData, float $timeout = 3.0): int|false
    {
        self::assertTimeout($timeout);
        $packet = self::pack($rawData);
        $sent = $socket->sendAll($packet, $timeout);
        // sendAll can return a positive short count on timeout.
        if ($sent !== strlen($packet)) {
            $socket->close();
            return false;
        }

        return $sent;
    }
}
