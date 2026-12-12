<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Content\PostFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostFormatterTest extends TestCase
{
    private PostFormatter $formatter;

    protected function setUp(): void
    {
        $authors = ['mike' => 'Mike', 'dave' => 'dave'];
        $this->formatter = new PostFormatter(
            static fn(string $name): ?string => $authors[strtolower($name)] ?? null,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function renderings(): iterable
    {
        yield 'plain text' => ['hello', '<p>hello</p>'];
        yield 'html is escaped' => ['<script>alert(1)</script>', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'];
        yield 'apostrophes stay apostrophes' => ["it's fine", '<p>it&apos;s fine</p>'];
        yield 'line break' => ["a\nb", "<p>a<br>\nb</p>"];
        yield 'paragraphs' => ["a\r\n\r\n\r\nb", "<p>a</p>\n<p>b</p>"];
        yield 'bold' => ['**loud**', '<p><strong>loud</strong></p>'];
        yield 'italic' => ['*soft*', '<p><em>soft</em></p>'];
        yield 'nested' => ['**very *nested***', '<p><strong>very <em>nested</em></strong></p>'];
        yield 'lone asterisks' => ['2 * 3 * 4', '<p>2 * 3 * 4</p>'];
        yield 'code is literal' => ['`**x** #y <b>`', '<p><code>**x** #y &lt;b&gt;</code></p>'];
        yield 'markdown link' => [
            '[a site](https://example.com/x?a=1&b=2)',
            '<p><a href="https://example.com/x?a=1&amp;b=2" rel="nofollow noopener noreferrer">a site</a></p>',
        ];
        yield 'link labels contain no other links' => [
            '[#punk with @mike at https://x.com](https://example.com)',
            '<p><a href="https://example.com" rel="nofollow noopener noreferrer">#punk with @mike at https://x.com</a></p>',
        ];
        yield 'link labels keep formatting' => [
            '[**loud** stuff](https://example.com)',
            '<p><a href="https://example.com" rel="nofollow noopener noreferrer"><strong>loud</strong> stuff</a></p>',
        ];
        yield 'javascript link is not a link' => [
            '[click](javascript:alert(1))',
            '<p>[click](javascript:alert(1))</p>',
        ];
        yield 'attribute breakout is escaped' => [
            '[x](https://e.com/"onmouseover="alert(1))',
            '<p>[x](<a href="https://e.com/" rel="nofollow noopener noreferrer">https://e.com/</a>&quot;onmouseover=&quot;alert(1))</p>',
        ];
        yield 'bare url drops trailing punctuation' => [
            'see https://example.com/page.',
            '<p>see <a href="https://example.com/page" rel="nofollow noopener noreferrer">https://example.com/page</a>.</p>',
        ];
        yield 'url fragment is not a tag' => [
            'https://e.com/#top',
            '<p><a href="https://e.com/#top" rel="nofollow noopener noreferrer">https://e.com/#top</a></p>',
        ];
        yield 'hashtag' => ['#Punk rock', '<p><a class="hashtag" href="/tag/punk">#Punk</a> rock</p>'];
        yield 'unicode hashtag' => ['#café', '<p><a class="hashtag" href="/tag/caf%C3%A9">#café</a></p>'];
        yield 'number is not a tag' => ['issue #42', '<p>issue #42</p>'];
        yield 'mention of an author' => ['hi @MIKE!', '<p>hi <a class="mention" href="/author/Mike">@MIKE</a>!</p>'];
        yield 'mention of nobody' => ['hi @nobody', '<p>hi @nobody</p>'];
        yield 'email is not a mention' => ['mail dave@example.com', '<p>mail dave@example.com</p>'];
    }

    #[DataProvider('renderings')]
    public function testToHtml(string $text, string $html): void
    {
        self::assertSame($html, $this->formatter->toHtml($text));
    }

    public function testEmptyTextRendersNothing(): void
    {
        self::assertSame('', $this->formatter->toHtml("  \n\n "));
    }

    public function testExtractTags(): void
    {
        self::assertSame(
            ['punk', 'café', 'live'],
            PostFormatter::extractTags("#Punk #punk #café\n**#live** `#notatag` https://e.com/#nope issue #7"),
        );
    }

    public function testExcerpt(): void
    {
        self::assertSame('a bold move', PostFormatter::excerpt("a **bold**\n\nmove"));
        self::assertSame('abcd…', PostFormatter::excerpt('abcdefgh', 5));
    }
}
