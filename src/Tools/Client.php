<?php

namespace EasySwoole\Socket\Tools;

use Swoole\Coroutine\Socket;

class Client
{
    private readonly Socket $socket;

    public function __construct(
        string $unixSock,
        ?int $port = null,
        private readonly float $timeout = 3.0,
        private readonly int $maxPackageLength = Protocol::MAX_PACKAGE_LENGTH
    ) {
        if ($maxPackageLength <= 0) {
            throw new \InvalidArgumentException('maximum package length must be greater than zero');
        }

        $port ??= 0;
        $this->socket = new Socket($port === 0 ? AF_UNIX : AF_INET, SOCK_STREAM);
        if (!$this->socket->connect($unixSock, $port, $timeout)) {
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

    public function isConnected(): bool
    {
        return !$this->socket->isClosed();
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

    public function send(string $rawData, bool $safeSend = false, float $timeout = 3.0): int|false
    {
        if ($safeSend && (!is_finite($timeout) || $timeout <= 0)) {
            throw new \InvalidArgumentException('safe send timeout must be greater than zero');
        }

        return Protocol::socketWriter($this->socket, $rawData, $safeSend ? $timeout : $this->timeout);
    }

    public function recv(float $timeout = 0): ?string
    {
        try {
            $body = Protocol::socketReader(
                $this->socket,
                $timeout === 0.0 ? $this->timeout : $timeout,
                $this->maxPackageLength
            );
        } catch (\LengthException $e) {
            $this->socket->errCode = SWOOLE_ERROR_PACKAGE_LENGTH_TOO_LARGE;
            $this->socket->errMsg = $e->getMessage();
            return null;
        } catch (\UnexpectedValueException $e) {
            $this->socket->errCode = $this->socket->errCode ?: SWOOLE_ERROR_PACKAGE_MALFORMED_DATA;
            $this->socket->errMsg = $e->getMessage();
            return null;
        }

        // A late response must not be read as the next request's reply.
        if ($body === null && !$this->socket->isClosed()) {
            $this->socket->close();
        }
        return $body;
    }
}
