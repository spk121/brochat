<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

use BroChat\Chat\ChatServer;
use BroChat\Chat\WebSocket\CloseCode;
use BroChat\Chat\WebSocket\Frame;
use BroChat\Chat\WebSocket\Server;
use BroChat\Model\User;
use DateTimeZone;

/**
 * The chat room over real TCP sockets, with the server driven in-process.
 */
final class ChatServerTest extends AppTestCase
{
    private ChatServer $room;
    private Server $server;
    private string $address;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $log = function (string $line): void {
            $this->log[] = $line;
        };
        $this->room = new ChatServer(
            $this->app->users,
            $this->app->chat,
            $this->app->chatTickets,
            $this->app->formatter,
            'https://bro.example',
            new DateTimeZone('UTC'),
            $log,
        );
        $this->server = new Server($this->room, $log);
        $this->address = $this->server->listen('tcp://127.0.0.1:0');
    }

    public function testTwoAuthorsChat(): void
    {
        $mike = $this->createAuthor('mike');
        $dave = $this->createAuthor('dave');

        $a = $this->join($mike);
        self::assertSame(['mike'], array_column($a['ready']['presence'], 'username'));
        $b = $this->join($dave);
        self::assertSame(['dave', 'mike'], array_column($b['ready']['presence'], 'username'));
        self::assertSame(['dave', 'mike'], array_column($this->receive($a['socket'])['presence'], 'username'));

        $this->send($a['socket'], ['type' => 'say', 'text' => 'hi @dave, *look*', 'ref' => 'r1']);
        self::assertSame(['type' => 'sent', 'ref' => 'r1'], $this->receive($a['socket']));
        foreach ([$a['socket'], $b['socket']] as $socket) {
            $event = $this->receive($socket);
            self::assertSame('message', $event['type']);
            self::assertSame('mike', $event['message']['author']['username']);
            self::assertSame('<p>hi <a class="mention" href="/author/dave">@dave</a>, <em>look</em></p>', $event['message']['html']);
        }

        // Messages from the web form appear on the next tick.
        $this->app->chat->add($dave->id, 'from the form');
        $this->room->onTick(microtime(true));
        self::assertSame('<p>from the form</p>', $this->receive($a['socket'])['message']['html']);

        fclose($b['socket']);
        self::assertSame(['mike'], array_column($this->receive($a['socket'])['presence'], 'username'));
    }

    public function testHistoryOnJoinAndReconnect(): void
    {
        $mike = $this->createAuthor();
        $first = $this->app->chat->add($mike->id, 'one');
        $this->app->chat->add($mike->id, 'two');

        $fresh = $this->join($mike);
        self::assertSame(['<p>one</p>', '<p>two</p>'], array_column($fresh['ready']['messages'], 'html'));

        $resumed = $this->join($mike, after: $first->id);
        self::assertSame(['<p>two</p>'], array_column($resumed['ready']['messages'], 'html'));
        self::assertFalse($resumed['ready']['reset']);
        self::assertTrue($fresh['ready']['reset']);
    }

    public function testTooFarBehindStartsAfresh(): void
    {
        $mike = $this->createAuthor();
        $first = $this->app->chat->add($mike->id, 'old');
        for ($i = 1; $i <= 201; $i++) {
            $this->app->chat->add($mike->id, "message {$i}");
        }

        // Rather than a partial catch-up with a hole after it, the client gets the latest 50 and is told to reset.
        $ready = $this->join($mike, after: $first->id)['ready'];
        self::assertTrue($ready['reset']);
        self::assertCount(50, $ready['messages']);
        self::assertSame('<p>message 201</p>', $ready['messages'][49]['html']);
    }

    public function testLastWordsBeforeClosingAreKept(): void
    {
        $mike = $this->createAuthor();
        $a = $this->join($mike);

        // Say something and leave in one packet, as a closing tab might.
        fwrite($a['socket'], (new Frame(Frame::TEXT, (string) json_encode(['type' => 'say', 'text' => 'bye'])))->encode(mask: true)
            . (new Frame(Frame::CLOSE, pack('n', CloseCode::GOING_AWAY)))->encode(mask: true));
        $this->pumpUntil(fn(): bool => $this->app->chat->recent() !== []);

        self::assertSame('bye', $this->app->chat->recent()[0]->body);
    }

    public function testRefusesBadTickets(): void
    {
        $mike = $this->createAuthor();

        $socket = $this->connect();
        $this->send($socket, ['type' => 'auth', 'ticket' => 'nonsense']);
        self::assertSame(CloseCode::POLICY_VIOLATION, $this->receiveClose($socket));

        $socket = $this->connect();
        $this->send($socket, ['type' => 'say', 'text' => 'sneaky']);
        self::assertSame(CloseCode::POLICY_VIOLATION, $this->receiveClose($socket));
        self::assertSame([], $this->app->chat->recent());

        // A ticket from before a password change no longer works.
        $ticket = $this->app->chatTickets->issue($mike, time());
        $this->app->users->setPassword($mike->id, 'a new password');
        $socket = $this->connect();
        $this->send($socket, ['type' => 'auth', 'ticket' => $ticket]);
        self::assertSame(CloseCode::POLICY_VIOLATION, $this->receiveClose($socket));
    }

    public function testRefusesOtherOrigins(): void
    {
        $response = $this->handshake($this->rawConnect(), 'https://evil.example');

        self::assertStringStartsWith('HTTP/1.1 403', $response);
    }

    public function testSwitchedOffAuthorIsKicked(): void
    {
        $mike = $this->createAuthor('mike');
        $dave = $this->createAuthor('dave');
        $a = $this->join($mike);
        $b = $this->join($dave);
        $this->receive($a['socket']); // dave's arrival

        $this->app->users->setActive($dave->id, false);
        $this->room->onTick(microtime(true) + 60);

        self::assertSame(CloseCode::POLICY_VIOLATION, $this->receiveClose($b['socket']));
        self::assertSame(['mike'], array_column($this->receive($a['socket'])['presence'], 'username'));
    }

    public function testRefusalsAreReported(): void
    {
        $a = $this->join($this->createAuthor());

        $this->send($a['socket'], ['type' => 'say', 'text' => '  ']);
        self::assertSame(['type' => 'error', 'error' => 'Say something first.', 'ref' => ''], $this->receive($a['socket']));

        $this->send($a['socket'], ['type' => 'dance']);
        self::assertSame('error', $this->receive($a['socket'])['type']);
    }

    // ---- a tiny WebSocket client ------------------------------------------------

    /**
     * @return array{socket: resource, ready: array<string, mixed>}
     */
    private function join(User $user, int $after = 0): array
    {
        $socket = $this->connect();
        $this->send($socket, ['type' => 'auth', 'ticket' => $this->app->chatTickets->issue($user, time()), 'after' => $after]);
        $ready = $this->receive($socket);
        self::assertSame('ready', $ready['type'], json_encode($ready) . implode("\n", $this->log));

        return ['socket' => $socket, 'ready' => $ready];
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $socket = $this->rawConnect();
        self::assertStringStartsWith('HTTP/1.1 101', $this->handshake($socket, 'https://bro.example'));

        return $socket;
    }

    /**
     * @return resource
     */
    private function rawConnect()
    {
        $socket = stream_socket_client('tcp://' . $this->address, $errno, $error, 1);
        self::assertIsResource($socket, (string) $error);
        stream_set_blocking($socket, false);

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function handshake($socket, string $origin): string
    {
        fwrite($socket, "GET /chat/socket HTTP/1.1\r\nHost: bro.example\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\n"
            . "Sec-WebSocket-Version: 13\r\nOrigin: {$origin}\r\n\r\n");

        $response = '';
        $this->pumpUntil(function () use ($socket, &$response): bool {
            $response .= (string) fread($socket, 8192);

            return str_contains($response, "\r\n\r\n");
        });

        return $response;
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $message
     */
    private function send($socket, array $message): void
    {
        fwrite($socket, (new Frame(Frame::TEXT, (string) json_encode($message)))->encode(mask: true));
    }

    /**
     * @param resource $socket
     * @return array<string, mixed>
     */
    private function receive($socket): array
    {
        $frame = $this->receiveFrame($socket);
        self::assertSame(Frame::TEXT, $frame->opcode, 'Expected a text frame, got opcode ' . $frame->opcode);
        $data = json_decode($frame->payload, true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param resource $socket
     */
    private function receiveClose($socket): int
    {
        $frame = $this->receiveFrame($socket);
        self::assertSame(Frame::CLOSE, $frame->opcode);
        // Finish the close handshake, as a browser would.
        fwrite($socket, (new Frame(Frame::CLOSE, substr($frame->payload, 0, 2)))->encode(mask: true));
        $this->server->pollOnce(0.01);

        return (ord($frame->payload[0]) << 8) | ord($frame->payload[1]);
    }

    /** @var array<int, string> unread bytes per client socket */
    private array $buffers = [];

    /**
     * @param resource $socket
     */
    private function receiveFrame($socket): Frame
    {
        $key = (int) $socket;
        $this->buffers[$key] ??= '';
        $frame = null;
        $this->pumpUntil(function () use ($socket, $key, &$frame): bool {
            $this->buffers[$key] .= (string) fread($socket, 65536);
            $frame = Frame::decode($this->buffers[$key], 1 << 20, requireMask: false);

            return $frame !== null;
        });
        self::assertInstanceOf(Frame::class, $frame);

        return $frame;
    }

    /**
     * Run the server until $done returns true, for at most two seconds.
     *
     * @param \Closure(): bool $done
     */
    private function pumpUntil(\Closure $done): void
    {
        $deadline = microtime(true) + 2;
        while (microtime(true) < $deadline) {
            $this->server->pollOnce(0.01);
            if ($done()) {
                return;
            }
        }
        self::fail("Timed out waiting for the server.\n" . implode("\n", $this->log));
    }
}
