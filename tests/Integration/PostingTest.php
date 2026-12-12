<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

final class PostingTest extends AppTestCase
{
    public function testEmptySiteShowsFrontPage(): void
    {
        $response = $this->get('/');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Nothing posted yet', $response->body);
        self::assertStringContainsString("default-src 'self'", $response->headers['Content-Security-Policy'] ?? '');
    }

    public function testWritingRequiresLogin(): void
    {
        self::assertRedirect($this->get('/write'), '/login?next=%2Fwrite');
        self::assertSame(401, $this->post('/write', ['body' => 'sneaky'])->status);
    }

    public function testFormsRequireCsrfToken(): void
    {
        $this->loginAs($this->createAuthor());

        $response = $this->post('/write', ['body' => 'hello'], withCsrf: false);

        self::assertSame(400, $response->status);
        self::assertStringContainsString('form expired', $response->body);
    }

    public function testWriteAndReadAPost(): void
    {
        $this->loginAs($this->createAuthor());
        self::assertSame(200, $this->get('/write')->status);

        $response = $this->post('/write', ['body' => "Saw a great #Punk show with @mike\n\nIt's loud <3"]);
        self::assertRedirect($response, '/post/saw-a-great-show-with');

        $page = $this->get('/post/saw-a-great-show-with')->body;
        self::assertStringContainsString('<a class="hashtag" href="/tag/punk">#Punk</a>', $page);
        self::assertStringContainsString('<a class="mention" href="/author/mike">@mike</a>', $page);
        self::assertStringContainsString('It&apos;s loud &lt;3', $page);
        self::assertStringContainsString('/post/saw-a-great-show-with/edit', $page);

        self::assertStringContainsString('Saw a great', $this->get('/')->body);
        self::assertStringContainsString('Saw a great', $this->get('/tag/punk')->body);
        self::assertStringContainsString('Saw a great', $this->get('/tag/PUNK')->body);
        self::assertStringContainsString('Saw a great', $this->get('/author/mike')->body);
    }

    public function testEmptyPostIsRejected(): void
    {
        $this->loginAs($this->createAuthor());

        $response = $this->post('/write', ['body' => '   ']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('Write something or add a photo', $response->body);
    }

    public function testOverlongPostIsRejectedAndTextKept(): void
    {
        $this->loginAs($this->createAuthor());
        $body = str_repeat('a', $this->app->config->postMaxLength + 1);

        $response = $this->post('/write', ['body' => $body]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString($body, $response->body);
    }

    public function testDuplicateSlugsGetASuffix(): void
    {
        $this->loginAs($this->createAuthor());

        self::assertRedirect($this->post('/write', ['body' => 'Hello']), '/post/hello');
        self::assertRedirect($this->post('/write', ['body' => 'Hello']), '/post/hello-2');
    }

    public function testEditKeepsSlugAndUpdatesTags(): void
    {
        $this->loginAs($this->createAuthor());
        $this->post('/write', ['body' => 'First draft #old']);
        $this->app->db->execute("UPDATE posts SET created_at = datetime(created_at, '-1 hour'), updated_at = datetime(updated_at, '-1 hour')");

        $response = $this->post('/post/first-draft/edit', ['body' => 'Second thoughts #new']);

        self::assertRedirect($response, '/post/first-draft');
        $page = $this->get('/post/first-draft')->body;
        self::assertStringContainsString('Second thoughts', $page);
        self::assertStringContainsString('Edited', $page);
        self::assertSame(404, $this->get('/tag/old')->status);
        self::assertSame(200, $this->get('/tag/new')->status);
    }

    public function testAuthorsCannotChangeEachOthersPosts(): void
    {
        $mike = $this->createAuthor('mike');
        $dave = $this->createAuthor('dave');
        $this->loginAs($mike);
        $this->post('/write', ['body' => 'Mine']);
        $this->logout();
        $this->loginAs($dave);

        self::assertStringNotContainsString('/post/mine/edit', $this->get('/post/mine')->body);
        self::assertSame(403, $this->get('/post/mine/edit')->status);
        self::assertSame(403, $this->post('/post/mine/edit', ['body' => 'Hijacked'])->status);
        self::assertSame(403, $this->post('/post/mine/delete')->status);
        self::assertStringContainsString('Mine', $this->get('/post/mine')->body);
    }

    public function testDeletePost(): void
    {
        $this->loginAs($this->createAuthor());
        $this->post('/write', ['body' => 'Regrettable #oops']);

        self::assertRedirect($this->post('/post/regrettable/delete'), '/');
        self::assertSame(404, $this->get('/post/regrettable')->status);
        self::assertSame(404, $this->get('/tag/oops')->status);
    }

    public function testPagination(): void
    {
        $author = $this->createAuthor();
        for ($i = 1; $i <= 21; $i++) {
            $this->app->posts->create($author->id, "post-{$i}", "Post number {$i}", [], []);
        }

        $first = $this->get('/')->body;
        self::assertStringContainsString('href="/?page=2"', $first);
        self::assertStringNotContainsString('← Newer', $first);

        $second = $this->get('/?page=2')->body;
        self::assertSame(1, substr_count($second, '<article'));
        self::assertStringContainsString('← Newer', $second);
        self::assertSame(404, $this->get('/?page=3')->status);
    }

    public function testAtomFeedIsWellFormed(): void
    {
        $this->loginAs($this->createAuthor());
        $this->post('/write', ['body' => 'Feed me #tasty & <stuff>']);

        $response = $this->get('/feed.xml');

        self::assertSame('application/atom+xml; charset=utf-8', $response->headers['Content-Type']);
        $xml = simplexml_load_string($response->body);
        self::assertNotFalse($xml);
        self::assertSame('https://bro.example/post/feed-me-stuff', (string) $xml->entry[0]->id);
        self::assertStringContainsString('href="https://bro.example/tag/tasty"', (string) $xml->entry[0]->content);
    }

    public function testUnknownPagesAre404(): void
    {
        self::assertSame(404, $this->get('/nope')->status);
        self::assertSame(404, $this->get('/post/nope')->status);
        self::assertSame(404, $this->get('/author/nobody')->status);
    }

    public function testEditFormKeepsPhotoChangesWhenShowingErrors(): void
    {
        $mike = $this->createAuthor();
        $photo = new \BroChat\Content\ProcessedPhoto('2026/12/a.jpg', '2026/12/a.thumb.jpg', 100, 100);
        $post = $this->app->posts->create($mike->id, 'snap', 'Snap', [], [$photo]);
        $photoId = $post->photos[0]->id;
        $this->loginAs($mike);

        $response = $this->post('/post/snap/edit', [
            'body' => str_repeat('a', $this->app->config->postMaxLength + 1),
            'alt' => [$photoId => 'A dog on a skateboard'],
            'remove_photos' => [(string) $photoId],
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('value="A dog on a skateboard"', $response->body);
        self::assertStringContainsString('value="' . $photoId . '" checked', $response->body);
    }

    public function testAtomUpdatedReflectsEditsToOlderPosts(): void
    {
        $mike = $this->createAuthor();
        $this->app->posts->create($mike->id, 'older', 'Older', [], []);
        $this->app->posts->create($mike->id, 'newer', 'Newer', [], []);
        $this->app->db->execute("UPDATE posts SET created_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00' WHERE slug = 'newer'");
        $this->app->db->execute("UPDATE posts SET created_at = '2019-01-01 00:00:00', updated_at = '2021-06-01 00:00:00' WHERE slug = 'older'");

        $xml = simplexml_load_string($this->get('/feed.xml')->body) ?: self::fail();

        self::assertSame('2021-06-01T00:00:00+00:00', (string) $xml->updated);
    }

    public function testSlugIsChosenInsideTheInsert(): void
    {
        $mike = $this->createAuthor();
        $this->app->posts->create($mike->id, 'post', 'first', [], []);

        $post = $this->app->posts->create($mike->id, 'post', 'second', [], []);

        self::assertSame('post-2', $post->slug);
    }
}
