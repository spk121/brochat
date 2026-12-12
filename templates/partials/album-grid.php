<?php
/**
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\Album> $albums
 */
?>
<ul class="album-grid">
    <?php foreach ($albums as $album): ?>
        <li>
            <a href="/music/album/<?= $album->id ?>">
                <?php if ($album->hasCover): ?>
                    <img class="album-cover" src="/music/cover/<?= $album->id ?>" alt="" loading="lazy" width="160" height="160">
                <?php else: ?>
                    <span class="album-cover album-cover-blank" aria-hidden="true">♪</span>
                <?php endif ?>
                <span class="album-title"><?= $this->e($album->title) ?></span>
                <span class="album-artist muted"><?= $this->e($album->artist) ?><?= $album->year !== null ? ' · ' . $album->year : '' ?></span>
            </a>
        </li>
    <?php endforeach ?>
</ul>
