<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

use Closure;
use RuntimeException;

/**
 * A single-process WebSocket server built on stream_select().
 *
 * One process serves every client: it waits until some socket is readable
 * or writable, handles exactly that, and goes back to waiting. That is
 * plenty for a handful of friends and needs no extensions or libraries.
 */
final class Server
{
    private const float TICK_SECONDS = 1.0;
    private const float HANDSHAKE_TIMEOUT = 10.0;
    /** How long a closing connection gets to finish the close handshake. */
    private const float CLOSE_TIMEOUT = 5.0;
    private const float PING_AFTER = 30.0;
    private const float DROP_AFTER = 75.0;
    private const float STOP_GRACE = 3.0;
    private const int MAX_CONNECTIONS = 200;
    private const int READ_CHUNK = 16384;

    /** @var resource|null */
    private $listener = null;
    /** @var array<int, Connection> keyed by Connection::$id */
    private array $connections = [];
    /** @var array<int, true> connections the handler has seen open and not yet seen close */
    private array $announced = [];
    /** @var array<int, float> when each closing connection was first seen closing */
    private array $closingSince = [];
    private bool $running = false;
    private bool $stopping = false;
    private float $stopDeadline = 0.0;

    /**
     * @param Closure(): float $clock seconds; injectable for tests
     * @param Closure(string): void $log
     */
    public function __construct(
        private readonly Handler $handler,
        private readonly Closure $log,
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * Start listening, e.g. on "tcp://127.0.0.1:8765".
     *
     * @return string the address actually bound, useful with port 0
     */
    public function listen(string $address): string
    {
        $listener = @stream_socket_server($address, $errno, $error);
        if ($listener === false) {
            throw new RuntimeException("Cannot listen on {$address}: {$error} ({$errno})");
        }
        stream_set_blocking($listener, false);
        $this->listener = $listener;

        return (string) stream_socket_get_name($listener, false);
    }

    /**
     * Serve clients until stop() is called.
     */
    public function run(): void
    {
        if ($this->listener === null) {
            throw new RuntimeException('Call listen() before run().');
        }
        $this->running = true;
        $lastTick = 0.0;

        while ($this->running) {
            $this->pollOnce(self::TICK_SECONDS);

            $now = $this->now();
            if ($now - $lastTick >= self::TICK_SECONDS) {
                $lastTick = $now;
                $this->housekeeping($now);
                $this->handler->onTick($now);
                // The handler may have closed connections (e.g. kicked someone): settle and flush them.
                foreach ($this->connections as $connection) {
                    $this->settle($connection);
                    $this->write($connection);
                }
            }

            if ($this->stopping && $now > $this->stopDeadline) {
                // Clients that haven't answered the close handshake by now aren't going to.
                foreach ($this->connections as $connection) {
                    $this->disconnect($connection);
                }
            }
            if ($this->stopping && $this->connections === []) {
                $this->running = false;
            }
        }

        fclose($this->listener);
        $this->listener = null;
    }

    /**
     * Ask every client to close, then stop once they have (or after the drop timeout).
     */
    public function stop(): void
    {
        $this->stopping = true;
        $this->stopDeadline = $this->now() + self::STOP_GRACE;
        foreach ($this->connections as $connection) {
            $connection->close(CloseCode::GOING_AWAY, 'Server shutting down');
            if ($connection->state() === ConnectionState::Handshaking) {
                $this->disconnect($connection);
            }
        }
        if ($this->connections === []) {
            $this->running = false;
        }
    }

    /**
     * @return list<Connection> connections that have completed the handshake
     */
    public function openConnections(): array
    {
        return array_values(array_filter($this->connections, static fn(Connection $c): bool => $c->isOpen()));
    }

    /**
     * Wait up to $timeout seconds for socket activity and handle it.
     */
    public function pollOnce(float $timeout): void
    {
        $listener = $this->listener ?? throw new RuntimeException('Call listen() first.');
        $read = [$listener];
        $write = [];
        foreach ($this->connections as $connection) {
            $read[] = $connection->stream;
            if ($connection->hasOutgoing()) {
                $write[] = $connection->stream;
            }
        }
        $except = null;

        $seconds = (int) $timeout;
        $micro = (int) (($timeout - $seconds) * 1_000_000);
        $ready = @stream_select($read, $write, $except, $seconds, $micro);
        if ($ready === false) {
            // Interrupted by a signal, e.g. SIGTERM; the caller's loop decides what next.
            return;
        }

        foreach ($read as $stream) {
            if ($stream === $listener) {
                $this->accept($listener);
            } elseif (($connection = $this->connectionFor($stream)) !== null) {
                $this->read($connection);
            }
        }
        foreach ($write as $stream) {
            $connection = $this->connectionFor($stream);
            if ($connection !== null) {
                $this->write($connection);
            }
        }
    }

    /**
     * @param resource $listener
     */
    private function accept($listener): void
    {
        $stream = @stream_socket_accept($listener, 0, $peer);
        if ($stream === false) {
            return;
        }
        if ($this->stopping || count($this->connections) >= self::MAX_CONNECTIONS) {
            fclose($stream);

            return;
        }
        stream_set_blocking($stream, false);
        $connection = new Connection($stream, (string) $peer, $this->now());
        $this->connections[$connection->id] = $connection;
    }

    private function read(Connection $connection): void
    {
        $bytes = @fread($connection->stream, self::READ_CHUNK);
        if ($bytes === false || ($bytes === '' && feof($connection->stream))) {
            $this->disconnect($connection);

            return;
        }

        try {
            $received = $connection->receive($bytes, $this->now());
            if ($connection->state() === ConnectionState::Handshaking) {
                if ($received !== []) {
                    $this->handshake($connection, $received[0]);
                }
            } else {
                foreach ($received as $message) {
                    if ($connection->acceptsMessages()) {
                        $this->handler->onMessage($connection, $message);
                    }
                }
            }
        } catch (HandshakeException $e) {
            ($this->log)("Bad handshake from {$connection->peer}: {$e->getMessage()}");
            $connection->rejectHandshake(400, 'Bad Request');
        } catch (ProtocolException $e) {
            ($this->log)("Protocol error from {$connection->peer}: {$e->getMessage()}");
            $connection->close($e->closeCode, $e->getMessage());
        }

        $this->settle($connection);
        $this->write($connection);
    }

    private function handshake(Connection $connection, string $head): void
    {
        $handshake = Handshake::parse($head);
        $refusal = $this->handler->authorizeHandshake($handshake);
        if ($refusal !== null) {
            ($this->log)("Refused {$connection->peer}: {$refusal}");
            $connection->rejectHandshake(403, 'Forbidden');

            return;
        }
        $connection->completeHandshake($handshake);
        $this->announced[$connection->id] = true;
        $this->handler->onOpen($connection);
    }

    private function write(Connection $connection): void
    {
        if ($connection->hasOutgoing()) {
            $written = @fwrite($connection->stream, $connection->outgoing());
            if ($written === false) {
                $this->disconnect($connection);

                return;
            }
            $connection->acknowledgeWritten($written);
        }
        if ($connection->isFinished()) {
            $this->disconnect($connection);
        }
    }

    private function housekeeping(float $now): void
    {
        foreach ($this->connections as $connection) {
            $timedOut = match ($connection->state()) {
                ConnectionState::Handshaking => $now - $connection->createdAt > self::HANDSHAKE_TIMEOUT,
                ConnectionState::Open => !$connection->checkAlive($now, self::PING_AFTER, self::DROP_AFTER),
                default => $now - ($this->closingSince[$connection->id] ??= $now) > self::CLOSE_TIMEOUT,
            };
            if ($timedOut) {
                $this->disconnect($connection);
            } elseif ($connection->hasOutgoing()) {
                $this->write($connection);
            }
        }
    }

    private function disconnect(Connection $connection): void
    {
        if (!isset($this->connections[$connection->id])) {
            return;
        }
        unset($this->connections[$connection->id], $this->closingSince[$connection->id]);
        $connection->markClosed();
        $this->settle($connection);
        @fclose($connection->stream);
    }

    /**
     * Tell the handler, exactly once, when a connection it saw open stops being open
     * for any reason: the client closed, a protocol error, a timeout, or the app itself.
     */
    private function settle(Connection $connection): void
    {
        if (isset($this->announced[$connection->id]) && !$connection->isOpen()) {
            unset($this->announced[$connection->id]);
            $this->handler->onClose($connection);
        }
    }

    /**
     * @param resource $stream
     */
    private function connectionFor($stream): ?Connection
    {
        foreach ($this->connections as $connection) {
            if ($connection->stream === $stream) {
                return $connection;
            }
        }

        return null;
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }
}
