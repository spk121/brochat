<?php

declare(strict_types=1);

namespace BroChat\Chat;

use BroChat\Chat\WebSocket\CloseCode;
use BroChat\Chat\WebSocket\Connection;
use BroChat\Chat\WebSocket\Handler;
use BroChat\Chat\WebSocket\Handshake;
use BroChat\Clock;
use BroChat\Content\PostFormatter;
use BroChat\Model\ChatMessage;
use BroChat\Repository\ChatRepository;
use BroChat\Repository\UserRepository;
use Closure;
use DateTimeZone;
use JsonException;
use Throwable;

/**
 * The chat room, as seen by the WebSocket server.
 *
 * Protocol, one JSON object per text message:
 *
 *   client → server
 *     {"type": "auth", "ticket": "…", "after": 123}   first message; "after" is optional
 *     {"type": "say", "text": "…"}
 *
 *   server → client
 *     {"type": "ready", "you": {…}, "messages": [message…], "presence": [person…]}
 *     {"type": "message", "message": message}
 *     {"type": "presence", "presence": [person…]}
 *     {"type": "error", "error": "…"}
 *
 *   message = {"id", "author": person, "html", "iso", "time"}
 *   person  = {"username", "displayName"}
 *
 * New messages are found by polling the database every tick, so messages
 * sent through the plain web form appear live too.
 */
final class ChatServer implements Handler
{
    private const float AUTH_TIMEOUT = 10.0;
    private const float RECHECK_EVERY = 15.0;
    private const int RECENT_ON_JOIN = 50;

    /** @var array<int, Connection> every open connection, keyed by id */
    private array $connections = [];
    /** @var array<int, float> unauthenticated connections and when they must have authenticated */
    private array $authDeadlines = [];
    private int $lastBroadcastId;
    private float $lastRecheck = 0.0;

    /**
     * @param Closure(string): void $log
     */
    public function __construct(
        private readonly UserRepository $users,
        private readonly ChatRepository $messages,
        private readonly ChatTicket $tickets,
        private readonly PostFormatter $formatter,
        private readonly string $allowedOrigin,
        private readonly DateTimeZone $timezone,
        private readonly Closure $log,
    ) {
        $this->lastBroadcastId = $messages->latestId();
    }

    public function authorizeHandshake(Handshake $handshake): ?string
    {
        // Browsers always send Origin; this stops other sites' pages using a visitor's browser.
        $origin = $handshake->header('Origin');

        return $origin === $this->allowedOrigin ? null : "origin '{$origin}' is not allowed";
    }

    public function onOpen(Connection $connection): void
    {
        $this->connections[$connection->id] = $connection;
        $this->authDeadlines[$connection->id] = microtime(true) + self::AUTH_TIMEOUT;
    }

    public function onMessage(Connection $connection, string $message): void
    {
        try {
            $data = json_decode($message, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || !is_string($data['type'] ?? null)) {
            $connection->close(CloseCode::UNSUPPORTED_DATA, 'Expected JSON');

            return;
        }

        try {
            $client = $connection->attachment instanceof ChatClient ? $connection->attachment : null;
            match (true) {
                $client === null && $data['type'] === 'auth' => $this->authenticate($connection, $data),
                $client === null => $connection->close(CloseCode::POLICY_VIOLATION, 'Authenticate first'),
                $data['type'] === 'say' => $this->say($connection, $client, $data),
                default => $this->send($connection, ['type' => 'error', 'error' => 'Unknown message type']),
            };
        } catch (Throwable $e) {
            ($this->log)('Error handling a message: ' . $e);
            $connection->close(CloseCode::INTERNAL_ERROR, 'Server error');
        }
    }

    public function onClose(Connection $connection): void
    {
        unset($this->connections[$connection->id], $this->authDeadlines[$connection->id]);
        if ($connection->attachment instanceof ChatClient) {
            $this->broadcastPresence();
        }
    }

    public function onTick(float $now): void
    {
        $clock = microtime(true);
        foreach ($this->authDeadlines as $id => $deadline) {
            if ($clock > $deadline) {
                $this->connections[$id]->close(CloseCode::POLICY_VIOLATION, 'Authenticate first');
            }
        }

        try {
            $this->broadcastNewMessages();
            if ($now - $this->lastRecheck >= self::RECHECK_EVERY) {
                $this->lastRecheck = $now;
                $this->recheckClients();
            }
        } catch (Throwable $e) {
            // Most likely the database is briefly locked; try again next tick.
            ($this->log)('Error during tick: ' . $e->getMessage());
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function authenticate(Connection $connection, array $data): void
    {
        $ticket = is_string($data['ticket'] ?? null) ? $this->tickets->verify($data['ticket'], time()) : null;
        $user = $ticket !== null ? $this->users->find($ticket['userId']) : null;
        if ($ticket === null || $user === null || !$user->isActive || $user->sessionEpoch !== $ticket['sessionEpoch']) {
            $connection->close(CloseCode::POLICY_VIOLATION, 'Not logged in');

            return;
        }

        $client = new ChatClient($user->id, $user->username, $user->displayName, $user->sessionEpoch);
        $connection->attachment = $client;
        unset($this->authDeadlines[$connection->id]);

        $after = $data['after'] ?? 0;
        $history = is_int($after) && $after > 0
            ? $this->messages->after($after)
            : $this->messages->recent(self::RECENT_ON_JOIN);

        $this->send($connection, [
            'type' => 'ready',
            'you' => self::person($client->username, $client->displayName),
            'messages' => array_map($this->present(...), $history),
            'presence' => $this->presence(),
        ]);
        $this->broadcastPresence($connection);
    }

    /**
     * @param array<mixed> $data
     */
    private function say(Connection $connection, ChatClient $client, array $data): void
    {
        $text = is_string($data['text'] ?? null) ? $data['text'] : '';
        $refusal = $this->messages->refusal($client->userId, $text);
        if ($refusal !== null) {
            $this->send($connection, ['type' => 'error', 'error' => $refusal]);

            return;
        }

        $this->messages->add($client->userId, $text);
        $this->broadcastNewMessages();
    }

    private function broadcastNewMessages(): void
    {
        foreach ($this->messages->after($this->lastBroadcastId) as $message) {
            $this->lastBroadcastId = $message->id;
            $this->broadcast(['type' => 'message', 'message' => $this->present($message)]);
        }
    }

    /**
     * Close the connections of anyone switched off or logged out since they joined.
     */
    private function recheckClients(): void
    {
        foreach ($this->connections as $connection) {
            $client = $connection->attachment;
            if (!$client instanceof ChatClient) {
                continue;
            }
            $user = $this->users->find($client->userId);
            if ($user === null || !$user->isActive || $user->sessionEpoch !== $client->sessionEpoch) {
                $connection->close(CloseCode::POLICY_VIOLATION, 'Logged out');
            }
        }
    }

    private function broadcastPresence(?Connection $except = null): void
    {
        $this->broadcast(['type' => 'presence', 'presence' => $this->presence()], $except);
    }

    /**
     * @return list<array{username: string, displayName: string}>
     */
    private function presence(): array
    {
        $people = [];
        foreach ($this->authenticated() as $connection) {
            /** @var ChatClient $client */
            $client = $connection->attachment;
            $people[$client->username] = self::person($client->username, $client->displayName);
        }
        uksort($people, strcasecmp(...));

        return array_values($people);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function broadcast(array $payload, ?Connection $except = null): void
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach ($this->authenticated() as $connection) {
            if ($connection !== $except) {
                $connection->sendText($json);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(Connection $connection, array $payload): void
    {
        $connection->sendText((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return list<Connection>
     */
    private function authenticated(): array
    {
        return array_values(array_filter(
            $this->connections,
            static fn(Connection $c): bool => $c->isOpen() && $c->attachment instanceof ChatClient,
        ));
    }

    /**
     * @return array{id: int, author: array{username: string, displayName: string}, html: string, iso: string, time: string}
     */
    private function present(ChatMessage $message): array
    {
        $date = Clock::parse($message->createdAt);

        return [
            'id' => $message->id,
            'author' => self::person($message->username, $message->displayName),
            'html' => $this->formatter->toHtml($message->body),
            'iso' => $date->format(DATE_ATOM),
            'time' => $date->setTimezone($this->timezone)->format('j M, g:i a'),
        ];
    }

    /**
     * @return array{username: string, displayName: string}
     */
    private static function person(string $username, string $displayName): array
    {
        return ['username' => $username, 'displayName' => $displayName];
    }
}
