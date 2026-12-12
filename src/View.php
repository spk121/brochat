<?php

declare(strict_types=1);

namespace BroChat;

use BroChat\Auth\Session;
use BroChat\Content\PostFormatter;
use BroChat\Model\Photo;
use BroChat\Model\Post;
use BroChat\Model\User;
use DateTimeZone;

/**
 * Renders plain-PHP templates. Templates run with `$this` bound to the
 * View, so they can call the helpers below, such as `$this->e($text)`.
 */
final class View
{
    public function __construct(
        private readonly string $templateDir,
        public readonly Config $config,
        private readonly Session $session,
        private readonly PostFormatter $formatter,
        public readonly ?User $user,
    ) {}

    /**
     * Render a template inside the site layout.
     *
     * @param array<string, mixed> $vars
     */
    public function page(string $template, array $vars = [], string $title = ''): string
    {
        return $this->render('layout', [
            'title' => $title,
            'content' => $this->render($template, $vars),
            'description' => $vars['description'] ?? $this->config->siteDescription,
        ]);
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function render(string $template, array $vars = []): string
    {
        $file = "{$this->templateDir}/{$template}.php";
        $render = function (string $__file, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            require $__file;
        };

        ob_start();
        try {
            $render($file, $vars);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /** Escape text for HTML element content and attribute values. */
    public function e(string|int|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . $this->e($this->session->csrfToken()) . '">';
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public function flashes(): array
    {
        return $this->session->takeFlashes();
    }

    public function postHtml(Post $post): string
    {
        return $this->formatter->toHtml($post->body);
    }

    /** Any author-written text as safe HTML, formatted like a post. */
    public function formatted(string $text): string
    {
        return $this->formatter->toHtml($text);
    }

    /**
     * A post's photos and text as HTML with absolute URLs, for feed readers.
     */
    public function feedContent(Post $post): string
    {
        $html = '';
        foreach ($post->photos as $photo) {
            $html .= '<p><img src="' . $this->e($this->absoluteUrl($this->mediaUrl($photo->filename)))
                . '" alt="' . $this->e($this->photoAlt($photo)) . '"></p>';
        }
        $html .= $this->postHtml($post);

        return str_replace(' href="/', ' href="' . $this->e($this->config->baseUrl) . '/', $html);
    }

    public function excerpt(string $text, int $length = 80): string
    {
        return PostFormatter::excerpt($text, $length);
    }

    public function mediaUrl(string $filename): string
    {
        return $this->config->mediaUrl . '/' . implode('/', array_map(rawurlencode(...), explode('/', $filename)));
    }

    public function photoAlt(Photo $photo): string
    {
        return $photo->altText !== '' ? $photo->altText : 'Photo';
    }

    public function postUrl(Post $post): string
    {
        return '/post/' . rawurlencode($post->slug);
    }

    public function authorUrl(string $username): string
    {
        return '/author/' . rawurlencode($username);
    }

    public function tagUrl(string $tag): string
    {
        return '/tag/' . rawurlencode($tag);
    }

    public function absoluteUrl(string $path): string
    {
        return $this->config->baseUrl . $path;
    }

    public function canEdit(Post $post): bool
    {
        return $this->user !== null && $this->user->id === $post->userId;
    }

    /** A stored UTC timestamp as an ISO 8601 string, for <time datetime> and feeds. */
    public function isoDate(string $stored): string
    {
        return Clock::parse($stored)->format(DATE_ATOM);
    }

    /** A chat message's time in the site's timezone; ChatServer sends the same format. */
    public function chatTime(string $stored): string
    {
        return Clock::parse($stored)->setTimezone(new DateTimeZone($this->config->timezone))->format('j M, g:i a');
    }

    /** Seconds as "3:05" or "1:02:03". */
    public function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return '';
        }
        $total = (int) round($seconds);
        $hours = intdiv($total, 3600);
        $clock = sprintf('%d:%02d', intdiv($total % 3600, 60), $total % 60);

        return $hours > 0 ? sprintf('%d:%s', $hours, str_pad($clock, 5, '0', STR_PAD_LEFT)) : $clock;
    }

    /** A stored UTC timestamp in the site's timezone, for people to read. */
    public function date(string $stored): string
    {
        $date = Clock::parse($stored)->setTimezone(new DateTimeZone($this->config->timezone));

        return $date->format('j M Y, g:i a');
    }
}
