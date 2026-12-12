<?php

declare(strict_types=1);

namespace BroChat\Content;

/**
 * A photo that has been validated and written to the media directory.
 */
final readonly class ProcessedPhoto
{
    public function __construct(
        public string $filename,
        public string $thumbnail,
        public int $width,
        public int $height,
    ) {}
}
