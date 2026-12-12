<?php

declare(strict_types=1);

namespace BroChat;

use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin wrapper around a PDO SQLite connection.
 */
final class Database
{
    private readonly PDO $pdo;
    private int $transactionDepth = 0;

    public function __construct(string $dsn)
    {
        $this->pdo = new PDO($dsn, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
    }

    public static function openFile(string $path): self
    {
        $db = new self('sqlite:' . $path);
        $db->pdo->exec('PRAGMA journal_mode = WAL');
        $db->pdo->exec('PRAGMA synchronous = NORMAL');

        return $db;
    }

    public static function inMemory(): self
    {
        return new self('sqlite::memory:');
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : $key,
                $value,
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->query($sql, $params)->fetchAll();
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /**
     * Run $work inside a transaction, committing on success and rolling back on error.
     *
     * The transaction is IMMEDIATE: it takes SQLite's write lock up front, so
     * a read-then-write inside $work cannot interleave with another writer.
     * Nested calls join the outer transaction.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        if ($this->transactionDepth > 0) {
            $this->transactionDepth++;
            try {
                return $work();
            } finally {
                $this->transactionDepth--;
            }
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->transactionDepth = 1;
        try {
            $result = $work();
            $this->pdo->exec('COMMIT');

            return $result;
        } catch (Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        } finally {
            $this->transactionDepth = 0;
        }
    }
}
