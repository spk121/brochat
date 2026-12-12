<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Content\Slugger;
use PHPUnit\Framework\TestCase;

final class SluggerTest extends TestCase
{
    public function testSlugifyUsesTheFirstFewWords(): void
    {
        self::assertSame('saw-the-dead-kennedys-last-night', Slugger::slugify('Saw the Dead Kennedys last night!! It was loud.'));
    }

    public function testSlugifyUsesTheFirstLineWithWords(): void
    {
        self::assertSame('second-line', Slugger::slugify("https://example.com\nSecond line\n\nThird"));
    }

    public function testSlugifyIgnoresLinksMentionsAndTags(): void
    {
        self::assertSame('look-at-this', Slugger::slugify('@dave look at https://example.com this #punk'));
    }

    public function testSlugifyTransliterates(): void
    {
        self::assertSame('creme-brulee-at-the-cafe', Slugger::slugify('Crème brûlée at the café'));
    }

    public function testSlugifyFallsBackForPhotoOnlyPosts(): void
    {
        self::assertSame('post', Slugger::slugify(''));
        self::assertSame('post', Slugger::slugify('🤘🤘'));
    }

    public function testSlugifyStaysShort(): void
    {
        self::assertLessThanOrEqual(50, strlen(Slugger::slugify(str_repeat('supercalifragilistic ', 6))));
    }

    public function testSlugForAvoidsTakenSlugs(): void
    {
        $taken = ['hello', 'hello-2'];
        $slugger = new Slugger(static fn(string $slug): bool => in_array($slug, $taken, true));

        self::assertSame('hello-3', $slugger->slugFor('Hello'));
        self::assertSame('goodbye', $slugger->slugFor('Goodbye'));
    }
}
