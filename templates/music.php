<?php
/**
 * @var \BroChat\View $this
 * @var string $query
 * @var list<\BroChat\Model\Album> $albums
 * @var list<\BroChat\Model\Track> $tracks
 * @var int $albumCount
 * @var int $trackCount
 * @var ?string $newerUrl
 * @var ?string $olderUrl
 */
$albumCount ??= 0;
$trackCount ??= 0;
$newerUrl ??= null;
$olderUrl ??= null;
?>
<div class="music" data-music-main>
    <header class="music-header">
        <h1><a href="/music">Music</a></h1>
        <form class="music-search" method="get" action="/music" role="search">
            <label for="music-q" class="visually-hidden">Search the music</label>
            <input type="search" id="music-q" name="q" value="<?= $this->e($query) ?>" placeholder="Artist, album or song">
            <button type="submit" class="button secondary">Search</button>
        </form>
    </header>

    <?php if ($query !== ''): ?>
        <?php if ($albums === [] && $tracks === []): ?>
            <p class="empty">Nothing matches “<?= $this->e($query) ?>”.</p>
        <?php endif ?>
        <?php if ($tracks !== []): ?>
            <h2>Songs</h2>
            <?= $this->render('partials/track-list', ['tracks' => $tracks, 'showAlbum' => true]) ?>
        <?php endif ?>
        <?php if ($albums !== []): ?>
            <h2>Albums</h2>
            <?= $this->render('partials/album-grid', ['albums' => $albums]) ?>
        <?php endif ?>
    <?php elseif ($albumCount === 0): ?>
        <p class="empty">The collection is empty. Copy music into the music folder on the server,
            then run <code>brochat music-scan</code>.</p>
    <?php else: ?>
        <p class="muted"><?= $albumCount ?> album<?= $albumCount === 1 ? '' : 's' ?>,
            <?= $trackCount ?> song<?= $trackCount === 1 ? '' : 's' ?>.</p>
        <?= $this->render('partials/album-grid', ['albums' => $albums]) ?>
        <?php if ($newerUrl !== null || $olderUrl !== null): ?>
            <nav class="pager" aria-label="Pages">
                <?php if ($newerUrl !== null): ?><a href="<?= $this->e($newerUrl) ?>">← Previous</a><?php endif ?>
                <?php if ($olderUrl !== null): ?><a class="older" href="<?= $this->e($olderUrl) ?>">More →</a><?php endif ?>
            </nav>
        <?php endif ?>
    <?php endif ?>
</div>
<?= $this->render('partials/player') ?>
