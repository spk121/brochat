<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Model\Post;
use BroChat\Repository\PostRepository;
use BroChat\Repository\UserRepository;
use BroChat\View;

/**
 * Public, read-only lists of posts.
 */
final class FeedController
{
    public const int PER_PAGE = 20;
    private const int ATOM_ENTRIES = 30;

    public function __construct(
        private readonly View $view,
        private readonly PostRepository $posts,
        private readonly UserRepository $users,
    ) {}

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $page = $request->page();
        $posts = $this->posts->latest(self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return $this->feed($posts, $page, '', '/');
    }

    /**
     * @param array<string, string> $params
     */
    public function tag(Request $request, array $params): Response
    {
        $tag = mb_strtolower($params['tag']);
        $page = $request->page();
        $posts = $this->posts->byTag($tag, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        if ($posts === [] && $page === 1) {
            throw HttpException::notFound("Nobody has posted anything tagged #{$tag} yet.");
        }

        return $this->feed($posts, $page, "#{$tag}", $this->view->tagUrl($tag), heading: "#{$tag}");
    }

    /**
     * @param array<string, string> $params
     */
    public function author(Request $request, array $params): Response
    {
        $author = $this->users->findByUsername($params['username']) ?? throw HttpException::notFound('No such author.');
        $page = $request->page();
        $posts = $this->posts->byAuthor($author->id, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return $this->feed($posts, $page, $author->displayName, $this->view->authorUrl($author->username), author: $author);
    }

    /**
     * @param array<string, string> $params
     */
    public function atom(Request $request, array $params): Response
    {
        $body = $this->view->render('atom', ['posts' => $this->posts->latest(self::ATOM_ENTRIES)]);

        return new Response($body, headers: ['Content-Type' => 'application/atom+xml; charset=utf-8']);
    }

    /**
     * @param list<Post> $posts one more than a page's worth, if there is a next page
     */
    private function feed(
        array $posts,
        int $page,
        string $title,
        string $baseUrl,
        string $heading = '',
        ?\BroChat\Model\User $author = null,
    ): Response {
        if ($posts === [] && $page > 1) {
            throw HttpException::notFound();
        }

        $body = $this->view->page('feed', [
            'posts' => array_slice($posts, 0, self::PER_PAGE),
            'heading' => $heading,
            'author' => $author,
            'newerUrl' => $page > 1 ? ($page === 2 ? $baseUrl : "{$baseUrl}?page=" . ($page - 1)) : null,
            'olderUrl' => count($posts) > self::PER_PAGE ? "{$baseUrl}?page=" . ($page + 1) : null,
        ], $page > 1 ? trim("{$title} · page {$page}") : $title);

        return new Response($body);
    }
}
