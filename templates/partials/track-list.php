<?php
/**
 * Songs, each a link to its file. app.js's player takes over the links.
 *
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\Track> $tracks
 * @var bool $showAlbum
 * @var string $albumArtist
 */
$albumArtist ??= '';
$multiDisc = count(array_unique(array_map(static fn(\BroChat\Model\Track $t): int => $t->discNumber ?? 1, $tracks))) > 1;
?>
<ol class="track-list" data-track-list>
    <?php foreach ($tracks as $track): ?>
        <li class="track" data-track="<?= $track->id ?>"
            data-src="/music/track/<?= $track->id ?>"
            data-title="<?= $this->e($track->title) ?>"
            data-artist="<?= $this->e($track->artist) ?>"
            data-album="<?= $this->e($track->albumTitle) ?>"
            data-album-url="/music/album/<?= $track->albumId ?>"
            data-cover="<?= $track->albumHasCover ? '/music/cover/' . $track->albumId : '' ?>"
            data-mime="<?= $this->e($track->mime) ?>">
            <span class="track-number muted"><?= $track->trackNumber !== null
                ? ($multiDisc ? ($track->discNumber ?? 1) . '-' : '') . $track->trackNumber : '' ?></span>
            <span class="track-main">
                <a class="track-link" href="/music/track/<?= $track->id ?>"><?= $this->e($track->title) ?></a>
                <?php if ($showAlbum || $track->artist !== $albumArtist): ?>
                    <span class="track-artist muted"><?= $this->e($track->artist) ?><?php if ($showAlbum): ?>
                        · <a href="/music/album/<?= $track->albumId ?>"><?= $this->e($track->albumTitle) ?></a><?php endif ?></span>
                <?php endif ?>
            </span>
            <span class="track-duration muted"><?= $this->e($this->duration($track->duration)) ?></span>
        </li>
    <?php endforeach ?>
</ol>
