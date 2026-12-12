<?php

declare(strict_types=1);

namespace BroChat\Http;

/**
 * Abort the request with an HTTP error status. The message is shown to the user.
 */
final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public static function notFound(string $message = ''): self
    {
        return new self(404, $message);
    }

    public static function forbidden(string $message = ''): self
    {
        return new self(403, $message);
    }

    private static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'That request did not make sense.',
            401 => 'Log in first.',
            403 => 'You are not allowed to do that.',
            404 => 'Nothing here.',
            405 => 'That method is not allowed here.',
            413 => 'That upload was too large.',
            default => 'Something went wrong.',
        };
    }
}
