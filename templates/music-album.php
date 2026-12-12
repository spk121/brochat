<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\Album $album
 * @var list<\BroChat\Model\Track> $tracks
 */
$total = array_sum(array_map(static fn(\BroChat\Model\Track $t): float => $t->duration ?? 0.0, $tracks));
?>
<div class="music" data-music-main>
    <p class="music-back"><a href="/music">← All music</a></p>
    <header class="album-header">
        <?php if ($album->hasCover): ?>
            <img class="album-cover" src="/music/cover/<?= $album->id ?>" alt="" width="200" height="200">
        <?php else: ?>
            <div class="album-cover album-cover-blank" aria-hidden="true">♪</div>
        <?php endif ?>
        <div>
            <h1><?= $this->e($album->title) ?></h1>
            <p class="album-artist">
                <a href="/music?q=<?= $this->e(rawurlencode($album->artist)) ?>"><?= $this->e($album->artist) ?></a>
            </p>
            <p class="muted">
                <?= $album->year !== null ? $album->year . ' · ' : '' ?><?= count($tracks) ?> song<?= count($tracks) === 1 ? '' : 's' ?>
                <?= $total > 0 ? ' · ' . $this->e($this->duration($total)) : '' ?>
            </p>
            <button type="button" class="button" data-play-all hidden>Play</button>
            <button type="button" class="button secondary" data-shuffle-all hidden>Shuffle</button>
        </div>
    </header>

    <?= $this->render('partials/track-list', ['tracks' => $tracks, 'showAlbum' => false, 'albumArtist' => $album->artist]) ?>
</div>
<?= $this->render('partials/player') ?>
