<?php

declare(strict_types=1);

namespace BroChat;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Formats timestamps the way the database stores them: UTC, 'Y-m-d H:i:s'.
 */
final class Clock
{
    public const string FORMAT = 'Y-m-d H:i:s';

    public static function now(string $modifier = 'now'): string
    {
        return (new DateTimeImmutable($modifier, new DateTimeZone('UTC')))->format(self::FORMAT);
    }

    public static function parse(string $stored): DateTimeImmutable
    {
        return new DateTimeImmutable($stored, new DateTimeZone('UTC'));
    }
}
