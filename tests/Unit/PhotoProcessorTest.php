<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Content\PhotoException;
use BroChat\Content\PhotoProcessor;
use BroChat\Tests\TempDirectory;
use PHPUnit\Framework\TestCase;

final class PhotoProcessorTest extends TestCase
{
    use TempDirectory;

    private string $mediaDir;
    private PhotoProcessor $processor;

    protected function setUp(): void
    {
        $this->mediaDir = $this->makeTempDirectory();
        $this->processor = new PhotoProcessor($this->mediaDir);
    }

    public function testLargeJpegIsResizedAndThumbnailed(): void
    {
        $source = $this->image(3000, 1500, 'jpeg');

        $photo = $this->processor->process($source);

        self::assertSame([2048, 1024], [$photo->width, $photo->height]);
        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/[0-9a-f]{24}\.jpg$#', $photo->filename);
        self::assertSame([2048, 1024, IMAGETYPE_JPEG], array_slice((array) getimagesize("{$this->mediaDir}/{$photo->filename}"), 0, 3));
        self::assertSame([800, 400], array_slice((array) getimagesize("{$this->mediaDir}/{$photo->thumbnail}"), 0, 2));
    }

    public function testSmallImageIsNotEnlarged(): void
    {
        $photo = $this->processor->process($this->image(300, 200, 'jpeg'));

        self::assertSame([300, 200], [$photo->width, $photo->height]);
    }

    public function testPngStaysPng(): void
    {
        $photo = $this->processor->process($this->image(100, 100, 'png'));

        self::assertStringEndsWith('.png', $photo->filename);
        self::assertSame(IMAGETYPE_PNG, getimagesize("{$this->mediaDir}/{$photo->filename}")[2] ?? null);
    }

    public function testNonImageIsRejected(): void
    {
        $file = "{$this->mediaDir}/fake.jpg";
        file_put_contents($file, '<?php echo "hi";');

        $this->expectException(PhotoException::class);
        $this->processor->process($file);
    }

    public function testDeleteFilesRemovesThemAndIgnoresMissingOnes(): void
    {
        $photo = $this->processor->process($this->image(50, 50, 'jpeg'));

        $this->processor->deleteFiles($photo->filename, $photo->thumbnail, 'no/such.jpg');

        self::assertFileDoesNotExist("{$this->mediaDir}/{$photo->filename}");
        self::assertFileDoesNotExist("{$this->mediaDir}/{$photo->thumbnail}");
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function image(int $width, int $height, string $type): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 255, 0, 0));
        $path = "{$this->mediaDir}/source-" . bin2hex(random_bytes(4)) . ".{$type}";
        $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path);

        return $path;
    }
}
