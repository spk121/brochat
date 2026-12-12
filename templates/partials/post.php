<?php
/**
 * One post, as shown in feeds and on its own page.
 *
 * @var \BroChat\View $this
 * @var \BroChat\Model\Post $post
 * @var bool $permalink true on the post's own page
 */
$count = count($post->photos);
?>
<article class="post">
    <header class="post-meta">
        <a class="post-author" href="<?= $this->e($this->authorUrl($post->authorUsername)) ?>"><?= $this->e($post->authorDisplayName) ?></a>
        <a class="post-date" href="<?= $this->e($this->postUrl($post)) ?>">
            <time datetime="<?= $this->e($this->isoDate($post->createdAt)) ?>"><?= $this->e($this->date($post->createdAt)) ?></time>
        </a>
    </header>

    <?php if ($count > 0): ?>
        <div class="photos photos-<?= $count ?>">
            <?php foreach ($post->photos as $photo): ?>
                <a href="<?= $this->e($this->mediaUrl($photo->filename)) ?>">
                    <img src="<?= $this->e($this->mediaUrl($permalink ? $photo->filename : $photo->thumbnail)) ?>"
                         alt="<?= $this->e($this->photoAlt($photo)) ?>"
                         width="<?= $photo->width ?>" height="<?= $photo->height ?>"
                         loading="lazy" decoding="async">
                </a>
            <?php endforeach ?>
        </div>
    <?php endif ?>

    <?php if ($post->body !== ''): ?>
        <div class="post-body"><?= $this->postHtml($post) ?></div>
    <?php endif ?>

    <?php if ($permalink && ($post->isEdited() || $this->canEdit($post))): ?>
        <footer class="post-footer">
            <?php if ($post->isEdited()): ?>
                <span class="muted">Edited <?= $this->e($this->date($post->updatedAt)) ?></span>
            <?php endif ?>
            <?php if ($this->canEdit($post)): ?>
                <a href="<?= $this->e($this->postUrl($post)) ?>/edit">Edit</a>
                <form method="post" action="<?= $this->e($this->postUrl($post)) ?>/delete" data-confirm="Delete this post for good?">
                    <?= $this->csrfField() ?>
                    <button type="submit" class="link danger">Delete</button>
                </form>
            <?php endif ?>
        </footer>
    <?php endif ?>
</article>
