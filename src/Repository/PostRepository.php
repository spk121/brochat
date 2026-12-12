<?php

declare(strict_types=1);

namespace BroChat\Repository;

use BroChat\Clock;
use BroChat\Content\ProcessedPhoto;
use BroChat\Database;
use BroChat\Model\Photo;
use BroChat\Model\Post;

final class PostRepository
{
    private const string SELECT = 'SELECT p.*, u.username, u.display_name FROM posts p JOIN users u ON u.id = p.user_id';

    public function __construct(private readonly Database $db) {}

    public function findBySlug(string $slug): ?Post
    {
        return $this->hydrate($this->db->fetchAll(self::SELECT . ' WHERE p.slug = ?', [$slug]))[0] ?? null;
    }

    private function slugExists(string $slug): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM posts WHERE slug = ?', [$slug]) !== null;
    }

    /**
     * Newest posts first. Fetches one extra row so callers can tell whether another page exists.
     *
     * @return list<Post>
     */
    public function latest(int $limit, int $offset = 0): array
    {
        return $this->hydrate($this->db->fetchAll(
            self::SELECT . ' ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?',
            [$limit, $offset],
        ));
    }

    /**
     * @return list<Post>
     */
    public function byTag(string $tag, int $limit, int $offset = 0): array
    {
        return $this->hydrate($this->db->fetchAll(
            self::SELECT . '
             JOIN post_tags pt ON pt.post_id = p.id
             JOIN tags t ON t.id = pt.tag_id
             WHERE t.name = ?
             ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?',
            [$tag, $limit, $offset],
        ));
    }

    /**
     * @return list<Post>
     */
    public function byAuthor(int $userId, int $limit, int $offset = 0): array
    {
        return $this->hydrate($this->db->fetchAll(
            self::SELECT . ' WHERE p.user_id = ? ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset],
        ));
    }

    /**
     * Insert a post. Its slug is $baseSlug, or $baseSlug-2, -3… if that is taken;
     * the choice is made inside the insert's transaction, so concurrent posts can't collide.
     *
     * @param list<string> $tags
     * @param list<ProcessedPhoto> $photos
     */
    public function create(int $userId, string $baseSlug, string $body, array $tags, array $photos): Post
    {
        $slug = $this->db->transaction(function () use ($userId, $baseSlug, $body, $tags, $photos): string {
            $slug = $baseSlug;
            for ($n = 2; $this->slugExists($slug); $n++) {
                $slug = "{$baseSlug}-{$n}";
            }

            $now = Clock::now();
            $this->db->execute(
                'INSERT INTO posts (user_id, slug, body, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                [$userId, $slug, $body, $now, $now],
            );
            $postId = $this->db->lastInsertId();
            $this->replaceTags($postId, $tags);
            $this->addPhotos($postId, $photos);

            return $slug;
        });

        return $this->findBySlug($slug) ?? throw new \LogicException('Inserted post vanished');
    }

    /**
     * @param list<string> $tags
     * @param list<ProcessedPhoto> $newPhotos
     * @param list<int> $removePhotoIds
     * @param array<int, string> $altTexts photo id => alt text
     * @return list<Photo> the photos that were removed, so their files can be deleted
     */
    public function update(
        Post $post,
        string $body,
        array $tags,
        array $newPhotos = [],
        array $removePhotoIds = [],
        array $altTexts = [],
    ): array {
        return $this->db->transaction(function () use ($post, $body, $tags, $newPhotos, $removePhotoIds, $altTexts): array {
            $this->db->execute(
                'UPDATE posts SET body = ?, updated_at = ? WHERE id = ?',
                [$body, Clock::now(), $post->id],
            );
            $this->replaceTags($post->id, $tags);

            $removed = [];
            foreach ($post->photos as $photo) {
                if (in_array($photo->id, $removePhotoIds, true)) {
                    $this->db->execute('DELETE FROM photos WHERE id = ?', [$photo->id]);
                    $removed[] = $photo;
                } elseif (isset($altTexts[$photo->id])) {
                    $this->db->execute('UPDATE photos SET alt_text = ? WHERE id = ?', [$altTexts[$photo->id], $photo->id]);
                }
            }
            $this->addPhotos($post->id, $newPhotos);
            $this->deleteUnusedTags();

            return $removed;
        });
    }

    /**
     * @return list<Photo> the deleted post's photos, so their files can be deleted
     */
    public function delete(Post $post): array
    {
        $this->db->transaction(function () use ($post): void {
            $this->db->execute('DELETE FROM posts WHERE id = ?', [$post->id]);
            $this->deleteUnusedTags();
        });

        return $post->photos;
    }

    /**
     * @param list<string> $tags
     */
    private function replaceTags(int $postId, array $tags): void
    {
        $this->db->execute('DELETE FROM post_tags WHERE post_id = ?', [$postId]);
        foreach ($tags as $tag) {
            $this->db->execute('INSERT OR IGNORE INTO tags (name) VALUES (?)', [$tag]);
            $this->db->execute(
                'INSERT OR IGNORE INTO post_tags (post_id, tag_id) SELECT ?, id FROM tags WHERE name = ?',
                [$postId, $tag],
            );
        }
    }

    private function deleteUnusedTags(): void
    {
        $this->db->execute('DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM post_tags)');
    }

    /**
     * @param list<ProcessedPhoto> $photos
     */
    private function addPhotos(int $postId, array $photos): void
    {
        $position = (int) $this->db->fetchValue('SELECT COALESCE(MAX(position) + 1, 0) FROM photos WHERE post_id = ?', [$postId]);
        foreach ($photos as $photo) {
            $this->db->execute(
                'INSERT INTO photos (post_id, position, filename, thumbnail, width, height, alt_text, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$postId, $position++, $photo->filename, $photo->thumbnail, $photo->width, $photo->height, '', Clock::now()],
            );
        }
    }

    /**
     * Attach photos and tags to post rows using one query each, rather than one per post.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<Post>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $photos = [];
        foreach ($this->db->fetchAll("SELECT * FROM photos WHERE post_id IN ({$placeholders}) ORDER BY position, id", $ids) as $row) {
            $photos[(int) $row['post_id']][] = Photo::fromRow($row);
        }

        $tags = [];
        $tagRows = $this->db->fetchAll(
            "SELECT pt.post_id, t.name FROM post_tags pt JOIN tags t ON t.id = pt.tag_id
             WHERE pt.post_id IN ({$placeholders}) ORDER BY t.name",
            $ids,
        );
        foreach ($tagRows as $row) {
            $tags[(int) $row['post_id']][] = (string) $row['name'];
        }

        return array_map(
            static fn(array $row): Post => Post::fromRow($row, $photos[(int) $row['id']] ?? [], $tags[(int) $row['id']] ?? []),
            $rows,
        );
    }
}
