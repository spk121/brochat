<?php
/**
 * @var \BroChat\View $this
 * @var string $title
 * @var string $content
 * @var string $description
 */
$siteTitle = $this->config->siteTitle;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $this->e($title !== '' ? "{$title} · {$siteTitle}" : $siteTitle) ?></title>
    <meta name="description" content="<?= $this->e($description) ?>">
    <meta name="theme-color" content="#111111">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="alternate" type="application/atom+xml" title="<?= $this->e($siteTitle) ?>" href="/feed.xml">
    <script src="/assets/js/app.js" defer></script>
</head>
<body>
<header class="site-header">
    <a class="site-title" href="/"><?= $this->e($siteTitle) ?></a>
    <nav class="site-nav" aria-label="Main">
        <?php if ($this->user !== null): ?>
            <a class="button" href="/write">Write</a>
            <a href="/chat">Chat</a>
            <?php if ($this->config->musicEnabled()): ?><a href="/music">Music</a><?php endif ?>
            <a href="/authors">Authors</a>
            <a href="/account">Account</a>
            <form method="post" action="/logout">
                <?= $this->csrfField() ?>
                <button type="submit" class="link">Log out</button>
            </form>
        <?php else: ?>
            <a href="/login">Log in</a>
        <?php endif ?>
    </nav>
</header>

<main class="site-main">
    <?php foreach ($this->flashes() as $flash): ?>
        <p class="flash flash-<?= $this->e($flash['type']) ?>" role="status"><?= $this->e($flash['message']) ?></p>
    <?php endforeach ?>

    <?= $content ?>
</main>

<footer class="site-footer">
    <a href="/feed.xml">Atom feed</a>
</footer>
</body>
</html>
