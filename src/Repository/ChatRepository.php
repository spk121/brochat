<?php

declare(strict_types=1);

namespace BroChat\Repository;

use BroChat\Clock;
use BroChat\Database;
use BroChat\Model\ChatMessage;

/**
 * Chat messages. The database is the source of truth: the web form and the
 * WebSocket server both write here, and the server broadcasts what is new.
 */
final class ChatRepository
{
    public const int MAX_LENGTH = 1000;
    /** At most this many messages per author within RATE_WINDOW seconds. */
    public const int RATE_LIMIT = 10;
    public const int RATE_WINDOW = 10;

    private const string SELECT = 'SELECT m.*, u.username, u.display_name
        FROM chat_messages m JOIN users u ON u.id = m.user_id';

    public function __construct(private readonly Database $db) {}

    /**
     * Post a message, or say why not. The checks and the insert share one write
     * transaction, so the web form and the chat server can't both slip under the rate limit.
     *
     * @return ChatMessage|string the new message, or the reason it was refused
     */
    public function send(int $userId, string $body): ChatMessage|string
    {
        /** @var ChatMessage|string */
        return $this->db->transaction(
            fn(): ChatMessage|string => $this->refusal($userId, $body) ?? $this->add($userId, $body),
        );
    }

    /**
     * Why a message can't be sent, or null if it can.
     */
    public function refusal(int $userId, string $body): ?string
    {
        if (trim($body) === '') {
            return 'Say something first.';
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            return 'Keep chat messages under ' . self::MAX_LENGTH . ' characters.';
        }
        $recent = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM chat_messages WHERE user_id = ? AND created_at >= ?',
            [$userId, Clock::now('-' . self::RATE_WINDOW . ' seconds')],
        );
        if ($recent >= self::RATE_LIMIT) {
            return 'Slow down a little.';
        }

        return null;
    }

    /**
     * Insert without checks; use send() for anything an author typed.
     */
    public function add(int $userId, string $body): ChatMessage
    {
        $this->db->execute(
            'INSERT INTO chat_messages (user_id, body, created_at) VALUES (?, ?, ?)',
            [$userId, self::normalize($body), Clock::now()],
        );

        return $this->find($this->db->lastInsertId()) ?? throw new \LogicException('Inserted message vanished');
    }

    public function find(int $id): ?ChatMessage
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE m.id = ?', [$id]);

        return $row === null ? null : ChatMessage::fromRow($row);
    }

    /**
     * The latest messages, oldest first.
     *
     * @return list<ChatMessage>
     */
    public function recent(int $limit = 50): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' ORDER BY m.id DESC LIMIT ?', [$limit]);

        return array_reverse(array_map(ChatMessage::fromRow(...), $rows));
    }

    /**
     * Up to $limit messages newer than $afterId, oldest first.
     *
     * @return list<ChatMessage>
     */
    public function after(int $afterId, int $limit = 200): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE m.id > ? ORDER BY m.id LIMIT ?', [$afterId, $limit]);

        return array_map(ChatMessage::fromRow(...), $rows);
    }

    public function latestId(): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM chat_messages');
    }

    private static function normalize(string $body): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $body));
    }
}
