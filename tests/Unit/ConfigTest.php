<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function urls(): iterable
    {
        // [base_url, origin browsers send, default chat socket]
        yield 'https' => ['https://bro.example', 'https://bro.example', 'wss://bro.example/chat/socket'];
        yield 'explicit 443' => ['https://bro.example:443', 'https://bro.example', 'wss://bro.example/chat/socket'];
        yield 'explicit 80' => ['http://bro.example:80/', 'http://bro.example', 'ws://bro.example/chat/socket'];
        yield 'other port' => ['http://localhost:8080', 'http://localhost:8080', 'ws://localhost:8080/chat/socket'];
        yield 'with a path' => ['https://bro.example/blog', 'https://bro.example', 'wss://bro.example/chat/socket'];
    }

    #[DataProvider('urls')]
    public function testOriginAndChatSocket(string $baseUrl, string $origin, string $socket): void
    {
        $config = new Config(baseUrl: $baseUrl);

        self::assertSame($origin, $config->origin());
        self::assertSame($socket, $config->chatSocketUrl());
    }

    public function testChatUrlOverride(): void
    {
        self::assertSame('ws://localhost:8765', (new Config(chatUrl: 'ws://localhost:8765'))->chatSocketUrl());
    }
}
