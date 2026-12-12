<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

use BroChat\Model\ChatMessage;
use BroChat\Repository\ChatRepository;

final class ChatPageTest extends AppTestCase
{
    public function testOnlyForAuthors(): void
    {
        self::assertRedirect($this->get('/chat'), '/login?next=%2Fchat');

        $ticket = $this->get('/chat/ticket');
        self::assertSame(401, $ticket->status);
        self::assertSame('application/json', $ticket->headers['Content-Type']);
    }

    public function testPageCarriesSocketAndTicket(): void
    {
        $mike = $this->createAuthor();
        $this->loginAs($mike);

        $page = $this->get('/chat');

        self::assertSame(200, $page->status);
        self::assertSame('no-store', $page->headers['Cache-Control']);
        self::assertStringContainsString('data-socket-url="wss://bro.example/chat/socket"', $page->body);
        $ticket = preg_match('/data-ticket="([^"]+)"/', $page->body, $m) === 1 ? $m[1] : '';
        self::assertSame(['userId' => $mike->id, 'sessionEpoch' => 0], $this->app->chatTickets->verify($ticket, time()));
        self::assertStringContainsString("connect-src 'self' wss://bro.example;", $page->headers['Content-Security-Policy']);
    }

    public function testTicketEndpoint(): void
    {
        $mike = $this->createAuthor();
        $this->loginAs($mike);

        $response = $this->get('/chat/ticket');
        $data = json_decode($response->body, true);

        self::assertIsArray($data);
        self::assertIsString($data['ticket']);
        self::assertSame($mike->id, $this->app->chatTickets->verify($data['ticket'], time())['userId'] ?? null);
    }

    public function testFormFallback(): void
    {
        $this->loginAs($this->createAuthor());

        self::assertRedirect($this->post('/chat', ['text' => "hey **all**\r\nsecond line"]), '/chat#latest');

        $page = $this->get('/chat');
        self::assertStringContainsString('hey <strong>all</strong><br>', $page->body);
        self::assertStringContainsString('<a class="chat-author" href="/author/mike">Mike</a>', $page->body);
    }

    public function testFormRefusals(): void
    {
        $this->loginAs($this->createAuthor());

        $blank = $this->post('/chat', ['text' => '   ']);
        self::assertSame(422, $blank->status);
        self::assertStringContainsString('Say something first.', $blank->body);

        $long = $this->post('/chat', ['text' => str_repeat('x', ChatRepository::MAX_LENGTH + 1)]);
        self::assertSame(422, $long->status);

        for ($i = 0; $i < ChatRepository::RATE_LIMIT; $i++) {
            $this->post('/chat', ['text' => "message {$i}"]);
        }
        $tooFast = $this->post('/chat', ['text' => 'one more']);
        self::assertSame(422, $tooFast->status);
        self::assertStringContainsString('Slow down', $tooFast->body);
        self::assertStringContainsString('one more</textarea>', $tooFast->body, 'The text is kept');
    }

    public function testSendChecksAndInsertsTogether(): void
    {
        $mike = $this->createAuthor();

        self::assertSame('Say something first.', $this->app->chat->send($mike->id, ' '));
        $message = $this->app->chat->send($mike->id, " hi\r\n");
        self::assertInstanceOf(ChatMessage::class, $message);
        self::assertSame('hi', $message->body);
    }

    public function testNeedsCsrf(): void
    {
        $this->loginAs($this->createAuthor());

        self::assertSame(400, $this->post('/chat', ['text' => 'hi'], withCsrf: false)->status);
        self::assertSame([], $this->app->chat->recent());
    }
}
