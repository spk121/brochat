<?php

declare(strict_types=1);

namespace BroChat;

/**
 * Applies numbered SQL files from the migrations directory, once each, in order.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly string $migrationsDir,
    ) {}

    /**
     * @return list<string> names of the migrations that were applied
     */
    public function migrate(): array
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                name       TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL
            )',
        );

        $applied = array_column($this->db->fetchAll('SELECT name FROM schema_migrations'), 'name');
        $files = glob($this->migrationsDir . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $ran = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $applied, true)) {
                continue;
            }

            $sql = (string) file_get_contents($file);
            $this->db->transaction(function () use ($sql, $name): void {
                $this->db->exec($sql);
                $this->db->execute(
                    'INSERT INTO schema_migrations (name, applied_at) VALUES (?, ?)',
                    [$name, Clock::now()],
                );
            });
            $ran[] = $name;
        }

        return $ran;
    }
}
