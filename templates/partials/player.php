<?php
/**
 * The player bar. Only app.js shows it; without JavaScript, song links open the browser's own player.
 *
 * @var \BroChat\View $this
 */
?>
<section class="player" data-player hidden aria-label="Player">
    <img class="player-cover" data-player-cover alt="" width="48" height="48" hidden>
    <div class="player-info">
        <a class="player-title" data-player-title href="#"></a>
        <span class="player-artist muted" data-player-artist></span>
    </div>
    <div class="player-controls">
        <button type="button" class="link" data-player-prev aria-label="Previous song">⏮</button>
        <button type="button" class="link" data-player-next aria-label="Next song">⏭</button>
    </div>
    <audio class="player-audio" data-player-audio controls preload="metadata"></audio>
</section>
<script src="/assets/js/music.js" defer></script>
