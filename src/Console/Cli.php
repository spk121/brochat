<?php

declare(strict_types=1);

namespace BroChat\Console;

use BroChat\App;
use BroChat\Chat\ChatServer;
use BroChat\Chat\WebSocket\Server;
use BroChat\Migrator;
use BroChat\Music\MusicScanner;
use BroChat\Music\TagReader;
use DateTimeZone;

/**
 * Command-line administration: `bin/brochat <command>`.
 */
final class Cli
{
    private const string USAGE = <<<'TXT'
        Usage: bin/brochat <command> [arguments]

        Commands:
          migrate                     Create or upgrade the database.
          add-author <username>       Create an author account (asks for a password).
                     [display name]   Use this for the very first account.
          invite [note]               Print a single-use invite link.
          reset-link <username>       Print a single-use password-reset link.
          authors                     List authors.
          backup <file>               Write a consistent copy of the database to <file>.
          chat-server [address]       Run the chat's WebSocket server (default: chat_listen
                                      from the config, tcp://127.0.0.1:8765).
          music-scan                  Update the music library from the files in music_dir.

        TXT;

    public function __construct(
        private readonly App $app,
        private readonly string $rootDir,
    ) {}

    /**
     * @param list<string> $args
     */
    public function run(array $args): int
    {
        $command = array_shift($args) ?? 'help';

        try {
            return match ($command) {
                'migrate' => $this->migrate(),
                'add-author' => $this->addAuthor($args[0] ?? '', $args[1] ?? ''),
                'invite' => $this->invite(implode(' ', $args)),
                'reset-link' => $this->resetLink($args[0] ?? ''),
                'authors' => $this->authors(),
                'backup' => $this->backup($args[0] ?? ''),
                'music-scan' => $this->musicScan(),
                'chat-server' => $this->chatServer($args[0] ?? $this->app->config->chatListen),
                'help', '--help', '-h' => $this->help(),
                default => $this->fail("Unknown command: {$command}\n\n" . self::USAGE),
            };
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function migrate(): int
    {
        $ran = (new Migrator($this->app->db, $this->rootDir . '/migrations'))->migrate();
        $this->out($ran === [] ? 'Database is up to date.' : 'Applied: ' . implode(', ', $ran));

        return 0;
    }

    private function addAuthor(string $username, string $displayName): int
    {
        if ($username === '') {
            return $this->fail('Usage: bin/brochat add-author <username> [display name]');
        }
        $displayName = $displayName !== '' ? $displayName : $username;
        $password = $this->askHidden('Password: ');
        $confirm = $this->askHidden('Password again: ');

        $errors = $this->app->users->validateNewAccount($username, $displayName, $password, $confirm);
        if ($errors !== []) {
            return $this->fail(implode("\n", $errors));
        }

        $user = $this->app->users->create($username, $displayName, $password);
        $this->out("Created author @{$user->username}. Log in at {$this->app->config->baseUrl}/login");

        return 0;
    }

    private function invite(string $note): int
    {
        $token = $this->app->tokens->createInvite(null, $note);
        $this->out("{$this->app->config->baseUrl}/join/{$token}");

        return 0;
    }

    private function resetLink(string $username): int
    {
        $user = $this->app->users->findByUsername($username);
        if ($user === null) {
            return $this->fail("No author called '{$username}'.");
        }
        $token = $this->app->tokens->createPasswordReset($user->id, null);
        $this->out("{$this->app->config->baseUrl}/reset/{$token}");

        return 0;
    }

    private function authors(): int
    {
        foreach ($this->app->users->all() as $user) {
            $status = $user->isActive ? '' : ' (switched off)';
            $this->out(sprintf('%-20s %s%s', '@' . $user->username, $user->displayName, $status));
        }

        return 0;
    }

    private function backup(string $file): int
    {
        if ($file === '') {
            return $this->fail('Usage: bin/brochat backup <file>');
        }
        if (file_exists($file)) {
            return $this->fail("{$file} already exists.");
        }
        // VACUUM INTO makes a consistent, compacted copy even while the site is in use.
        $this->app->db->execute('VACUUM INTO ?', [$file]);
        $this->out("Database copied to {$file}. Remember to back up the media directory too: {$this->app->config->mediaDir}");

        return 0;
    }

    private function musicScan(): int
    {
        $config = $this->app->config;
        if (!$config->musicEnabled()) {
            return $this->fail('Set music_dir in the configuration first.');
        }
        $scanner = new MusicScanner(
            $this->app->db,
            $config->musicDir,
            $config->coverDir(),
            new TagReader(),
            static function (string $line): void {
                fwrite(STDERR, $line . "\n");
            },
        );
        $started = microtime(true);
        $stats = $scanner->scan();
        $this->out(sprintf(
            'Scanned %s in %.1fs: %d added, %d updated, %d removed, %d unchanged%s.',
            $config->musicDir,
            microtime(true) - $started,
            $stats['added'],
            $stats['updated'],
            $stats['removed'],
            $stats['unchanged'],
            $stats['failed'] > 0 ? ", {$stats['failed']} could not be read" : '',
        ));

        return 0;
    }

    private function chatServer(string $address): int
    {
        $config = $this->app->config;
        $log = static function (string $line): void {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] {$line}\n");
        };
        $room = new ChatServer(
            $this->app->users,
            $this->app->chat,
            $this->app->chatTickets,
            $this->app->formatter,
            $config->origin(),
            new DateTimeZone($config->timezone),
            $log,
        );
        $server = new Server($room, $log);
        $bound = $server->listen($address);

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, static function () use ($server, $log): void {
                    $log('Shutting down');
                    $server->stop();
                });
            }
        }

        $log("Chat server listening on {$bound}; accepting pages from {$config->origin()}");
        $server->run();

        return 0;
    }

    private function help(): int
    {
        $this->out(rtrim(self::USAGE));

        return 0;
    }

    private function askHidden(string $prompt): string
    {
        fwrite(STDOUT, $prompt);
        $interactive = function_exists('posix_isatty') && posix_isatty(STDIN);
        if ($interactive) {
            shell_exec('stty -echo');
        }
        $line = fgets(STDIN);
        if ($interactive) {
            shell_exec('stty echo');
            fwrite(STDOUT, "\n");
        }

        return rtrim((string) $line, "\r\n");
    }

    private function out(string $text): void
    {
        fwrite(STDOUT, $text . "\n");
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, $message . "\n");

        return 1;
    }
}
