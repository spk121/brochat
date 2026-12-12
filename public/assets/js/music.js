// The music player. Without this script, each song link opens the browser's own player.
//
// Moving between music pages swaps only the page's [data-music-main] part,
// so the player bar (and the song) keeps going while you browse.
'use strict';

(() => {
    const bar = document.querySelector('[data-player]');
    if (!bar) {
        return;
    }
    const audio = bar.querySelector('[data-player-audio]');
    const titleLink = bar.querySelector('[data-player-title]');
    const artistText = bar.querySelector('[data-player-artist]');
    const cover = bar.querySelector('[data-player-cover]');
    const STORAGE_KEY = 'brochat.player';

    let queue = [];   // [{id, src, title, artist, album, albumUrl, cover, mime}]
    let index = -1;

    const playable = (mime) => audio.canPlayType(mime) !== '';

    function trackFrom(item) {
        const d = item.dataset;
        return {
            id: d.track, src: d.src, title: d.title, artist: d.artist, album: d.album,
            albumUrl: d.albumUrl, cover: d.cover, mime: d.mime,
        };
    }

    function listTracks(list) {
        return [...list.querySelectorAll('[data-track]')].map(trackFrom).filter((track) => playable(track.mime));
    }

    // ---- playing --------------------------------------------------------------

    function playQueue(tracks, start = 0, autoplay = true, position = 0) {
        if (tracks.length === 0) {
            return;
        }
        queue = tracks;
        load(start, autoplay, position);
    }

    function load(newIndex, autoplay = true, position = 0) {
        if (newIndex < 0 || newIndex >= queue.length) {
            return;
        }
        index = newIndex;
        const track = queue[index];
        audio.src = track.src;
        if (position > 0) {
            audio.addEventListener('loadedmetadata', () => {
                audio.currentTime = position;
            }, { once: true });
        }
        if (autoplay) {
            audio.play().catch(() => { /* blocked until the user presses play */ });
        }

        bar.hidden = false;
        document.body.classList.add('has-player');
        titleLink.textContent = track.title;
        titleLink.href = track.albumUrl;
        artistText.textContent = track.album ? `${track.artist} · ${track.album}` : track.artist;
        cover.hidden = !track.cover;
        if (track.cover) {
            cover.src = track.cover;
        }

        if ('mediaSession' in navigator) {
            navigator.mediaSession.metadata = new MediaMetadata({
                title: track.title,
                artist: track.artist,
                album: track.album,
                artwork: track.cover ? [{ src: track.cover, sizes: '500x500', type: 'image/jpeg' }] : [],
            });
        }
        markPlaying();
        save();
    }

    function next() {
        if (index + 1 < queue.length) {
            load(index + 1);
        }
    }

    function previous() {
        // Like most players: back to the start of the song, unless it has only just begun.
        if (audio.currentTime > 3 || index === 0) {
            audio.currentTime = 0;
        } else {
            load(index - 1);
        }
    }

    function markPlaying() {
        const id = queue[index]?.id;
        for (const item of document.querySelectorAll('[data-track]')) {
            item.classList.toggle('playing', item.dataset.track === id);
        }
    }

    audio.addEventListener('ended', next);
    audio.addEventListener('error', () => {
        // A missing or broken file: say so briefly, then carry on.
        artistText.textContent = 'Couldn’t play this one. Skipping…';
        setTimeout(next, 1500);
    });
    bar.querySelector('[data-player-next]').addEventListener('click', next);
    bar.querySelector('[data-player-prev]').addEventListener('click', previous);

    if ('mediaSession' in navigator) {
        // Lock-screen, headphone and keyboard media controls.
        const actions = {
            play: () => audio.play(),
            pause: () => audio.pause(),
            nexttrack: next,
            previoustrack: previous,
            seekbackward: (details) => { audio.currentTime = Math.max(0, audio.currentTime - (details.seekOffset || 10)); },
            seekforward: (details) => { audio.currentTime += details.seekOffset || 10; },
            seekto: (details) => { audio.currentTime = details.seekTime; },
        };
        for (const [action, handler] of Object.entries(actions)) {
            try {
                navigator.mediaSession.setActionHandler(action, handler);
            } catch {
                // An action this browser doesn't support.
            }
        }
    }

    // ---- remembering the queue across reloads ---------------------------------

    function save() {
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ queue, index, position: audio.currentTime || 0 }));
        } catch {
            // Storage full or disabled: not worth bothering anyone about.
        }
    }

    let lastSave = 0;
    audio.addEventListener('timeupdate', () => {
        if (Date.now() - lastSave > 5000) {
            lastSave = Date.now();
            save();
        }
    });
    window.addEventListener('pagehide', save);

    function restore() {
        try {
            const saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null');
            if (saved && Array.isArray(saved.queue) && saved.queue[saved.index]) {
                playQueue(saved.queue, saved.index, false, saved.position);  // paused: no surprise noise
            }
        } catch {
            sessionStorage.removeItem(STORAGE_KEY);
        }
    }

    // ---- the page -------------------------------------------------------------

    function setUpPage() {
        for (const item of document.querySelectorAll('[data-track]')) {
            if (!playable(item.dataset.mime)) {
                item.classList.add('unplayable');
                item.title = 'This browser can’t play this file type.';
            }
        }
        const list = document.querySelector('[data-music-main] [data-track-list]');
        const playAll = document.querySelector('[data-play-all]');
        const shuffle = document.querySelector('[data-shuffle-all]');
        if (list && playAll && shuffle && listTracks(list).length > 0) {
            playAll.hidden = false;
            shuffle.hidden = false;
            playAll.addEventListener('click', () => playQueue(listTracks(list)));
            shuffle.addEventListener('click', () => {
                const tracks = listTracks(list);
                for (let i = tracks.length - 1; i > 0; i--) {
                    const j = Math.floor(Math.random() * (i + 1));
                    [tracks[i], tracks[j]] = [tracks[j], tracks[i]];
                }
                playQueue(tracks);
            });
        }
        markPlaying();
    }

    // Clicking a song plays it, then the rest of its list.
    document.addEventListener('click', (event) => {
        const link = event.target.closest('.track-link');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const item = link.closest('[data-track]');
        const list = link.closest('[data-track-list]');
        if (!item || !list || !playable(item.dataset.mime)) {
            return;  // let the browser try the file itself
        }
        event.preventDefault();
        const tracks = listTracks(list);
        playQueue(tracks, tracks.findIndex((track) => track.id === item.dataset.track));
    });

    // ---- moving between music pages without stopping the music ---------------

    const isMusicPage = (url) => url.origin === location.origin
        && (url.pathname === '/music' || url.pathname.startsWith('/music/album/'));

    // Each navigation gets a number; when a newer one has started, an older
    // response (or failure) is ignored so it cannot overwrite the newer page.
    let navigation = 0;

    async function navigate(url, push) {
        const current = ++navigation;
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            const html = await response.text();
            if (current !== navigation) {
                return;
            }
            const page = new DOMParser().parseFromString(html, 'text/html');
            const main = page.querySelector('[data-music-main]');
            if (!response.ok || !main || !isMusicPage(new URL(response.url))) {
                throw new Error('not a music page');
            }
            document.querySelector('[data-music-main]').replaceWith(main);
            document.title = page.title;
            if (push) {
                history.pushState({ music: true }, '', url);
            }
            window.scrollTo(0, 0);
            setUpPage();
        } catch {
            if (current !== navigation) {
                return;
            }
            location.href = url;  // e.g. logged out: let the browser handle it properly
        }
    }

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || link.classList.contains('track-link') || link.target || event.defaultPrevented
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }
        const url = new URL(link.href);
        if (isMusicPage(url)) {
            event.preventDefault();
            navigate(url.href, true);
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target.closest('.music-search');
        if (form) {
            event.preventDefault();
            const url = new URL(form.action);
            url.search = new URLSearchParams(new FormData(form)).toString();
            navigate(url.href, true);
        }
    });

    history.replaceState({ music: true }, '');
    window.addEventListener('popstate', (event) => {
        if (event.state?.music) {
            navigate(location.href, false);
        }
    });

    setUpPage();
    restore();
})();
