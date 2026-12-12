<?php
/**
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\Post> $posts
 * @var string $heading
 * @var ?\BroChat\Model\User $author
 * @var ?string $newerUrl
 * @var ?string $olderUrl
 */
?>
<?php if ($author !== null): ?>
    <section class="author-card">
        <h1><?= $this->e($author->displayName) ?></h1>
        <p class="muted">@<?= $this->e($author->username) ?></p>
        <?php if ($author->bio !== ''): ?>
            <p><?= nl2br($this->e($author->bio)) ?></p>
        <?php endif ?>
    </section>
<?php elseif ($heading !== ''): ?>
    <h1 class="feed-heading"><?= $this->e($heading) ?></h1>
<?php endif ?>

<?php if ($posts === []): ?>
    <p class="empty">Nothing posted yet.<?php if ($this->user !== null): ?> <a href="/write">Be the first.</a><?php endif ?></p>
<?php endif ?>

<?php foreach ($posts as $post): ?>
    <?= $this->render('partials/post', ['post' => $post, 'permalink' => false]) ?>
<?php endforeach ?>

<?php if ($newerUrl !== null || $olderUrl !== null): ?>
    <nav class="pager" aria-label="Pages">
        <?php if ($newerUrl !== null): ?><a href="<?= $this->e($newerUrl) ?>">← Newer</a><?php endif ?>
        <?php if ($olderUrl !== null): ?><a class="older" href="<?= $this->e($olderUrl) ?>">Older →</a><?php endif ?>
    </nav>
<?php endif ?>
