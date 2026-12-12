<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\Chat;

use BroChat\Chat\ChatTicket;
use BroChat\Model\User;
use BroChat\Tests\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ChatTicketTest extends TestCase
{
    use TempDirectory;

    private string $dir;
    private User $user;

    protected function setUp(): void
    {
        $this->dir = $this->makeTempDirectory();
        $this->user = new User(7, 'mike', 'Mike', '', true, null, null, '2026-01-01 00:00:00', sessionEpoch: 3);
    }

    public function testRoundTrip(): void
    {
        $ticket = (new ChatTicket($this->dir))->issue($this->user, 1000);

        // A second instance, as in the chat server process, reads the same secret.
        self::assertSame(['userId' => 7, 'sessionEpoch' => 3], (new ChatTicket($this->dir))->verify($ticket, 1000));
        self::assertSame(0600, fileperms($this->dir . '/chat.secret') & 0777);
    }

    public function testExpires(): void
    {
        $tickets = new ChatTicket($this->dir);
        $ticket = $tickets->issue($this->user, 1000);

        self::assertNotNull($tickets->verify($ticket, 1000 + ChatTicket::LIFETIME));
        self::assertNull($tickets->verify($ticket, 1001 + ChatTicket::LIFETIME));
    }

    public function testRejectsTamperingAndOtherSecrets(): void
    {
        $tickets = new ChatTicket($this->dir);
        $ticket = $tickets->issue($this->user, 1000);
        [$payload, $signature] = explode('.', $ticket);
        $forged = rtrim(strtr(base64_encode('{"u":1,"e":0,"x":9999}'), '+/', '-_'), '=');

        self::assertNull($tickets->verify("{$forged}.{$signature}", 1000));
        self::assertNull($tickets->verify($payload, 1000));
        self::assertNull($tickets->verify('', 1000));
        self::assertNull((new ChatTicket($this->makeTempDirectory()))->verify($ticket, 1000));
    }
}
