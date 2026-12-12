<?php

declare(strict_types=1);

namespace BroChat\Tests;

use PHPUnit\Framework\Attributes\After;

/**
 * Creates scratch directories for a test and deletes them afterwards.
 */
trait TempDirectory
{
    /** @var list<string> */
    private array $tempDirectories = [];

    protected function makeTempDirectory(): string
    {
        $dir = sys_get_temp_dir() . '/brochat-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirectories[] = $dir;

        return $dir;
    }

    #[After]
    protected function removeTempDirectories(): void
    {
        foreach ($this->tempDirectories as $dir) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
        $this->tempDirectories = [];
    }
}
