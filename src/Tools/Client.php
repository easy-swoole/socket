<?php

namespace EasySwoole\Socket\Tools;

use Swoole\Coroutine\Socket;

class Client
{
    private readonly Socket $socket;

    public function __construct(
        string $address,
        ?int $port = null,
        private readonly float $timeout = 3.0,
        private readonly int $maxPackageLength = Protocol::MAX_PACKAGE_LENGTH
    ) {
        Protocol::assertTimeout($timeout);
        Protocol::assertMaxPackageLength($maxPackageLength);

        $port ??= 0;
        $this->socket = new Socket($port === 0 ? AF_UNIX : AF_INET, SOCK_STREAM);
        if (!$this->socket->connect($address, $port, $timeout)) {
            throw new \RuntimeException(sprintf(
                'connection failed: [%d] %s',
                $this->socket->errCode,
                $this->socket->errMsg
            ), $this->socket->errCode);
        }
    }

    public function client(): Socket
    {
        return $this->socket;
    }

    public function getMaxPackageLength(): int
    {
        return $this->maxPackageLength;
    }

    public function isClosed(): bool
    {
        return $this->socket->isClosed();
    }

    public function getErrCode(): int
    {
        return $this->socket->errCode;
    }

    public function getErrMsg(): string
    {
        return $this->socket->errMsg;
    }

    public function close(): void
    {
        $this->socket->close();
    }

    public function send(string $rawData, ?float $timeout = null): int|false
    {
        return Protocol::socketWriter($this->socket, $rawData, $timeout ?? $this->timeout);
    }

    public function recv(?float $timeout = null): ?string
    {
        try {
            $body = Protocol::socketReader(
                $this->socket,
                $timeout ?? $this->timeout,
                $this->maxPackageLength
            );
        } catch (\LengthException $e) {
            $this->socket->errCode = SWOOLE_ERROR_PACKAGE_LENGTH_TOO_LARGE;
            $this->socket->errMsg = $e->getMessage();
            return null;
        } catch (\UnexpectedValueException $e) {
            if ($this->socket->errCode === 0) {
                $this->socket->errCode = SWOOLE_ERROR_PACKAGE_MALFORMED_DATA;
                $this->socket->errMsg = $e->getMessage();
            } else {
                $this->socket->errMsg .= ' ('.$e->getMessage().')';
            }
            return null;
        }

        // A late response must not be read as the next request's reply.
        if ($body === null && !$this->socket->isClosed()) {
            $this->socket->close();
        }
        return $body;
    }
}
