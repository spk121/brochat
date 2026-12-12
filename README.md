# Blog Engine 2025

[![CI](https://github.com/spk121/brochat/actions/workflows/ci.yml/badge.svg)](https://github.com/spk121/brochat/actions/workflows/ci.yml)

It is a new year.  Are you even a hacker if you aren't making another pointless blog engine?

I've thought of which stupid name I was going to give to Blog Engine 2025.  I started off calling it the Half-Butt Blog Engine, but, to fit in the 2025 vibe, I'm going to call it...

**BroChat**

## New Year, New Stupidity

I never made much progress on Blog Engine 2024. The theme for Blog Engine 2024 was to learn to be cloud native.  I learned a lot about cloud native: I learned that it is expensive.

For Blog Engine 2025, I'm going to focus on usability.  I want to be able to instantly post a quick text or photo.
1. I want it to be as easy to post on my own blog as it is to Twitter or Instagram.
   a. I should be able to take a pic from my phone straight into a blog post, like Instagram.
   b. I should be able to choose a pic already saved on my phone's gallery, preview it, and make a post.
   c. I should be able to make a plain text microblog (tweet-like) post on a very simple form which is just a text box and submit button
2. I want to finally get some decent security: SSL, a proper login scheme
3. Prefer server-side to javascript.
4. Create the ability to stream my personal music collection to me alone.  To stream my own music collection just to me seems legal as fair use, as far as I can tell.
5. Create some websockets app to practice that technology. Perhaps a chat room?

## Status

**Finished.** Everything below works and the tests pass, and there's
an install script for an Ubuntu 24.04 server (see
[INSTALL.md](INSTALL.md)). It was a learning project, though: it isn't
running anywhere and I'm not planning to develop it further.

## What it does

- **Posting from a phone.** One text box, a *Take photo* button that opens
  the camera, and a *Choose photos* button for the gallery, with previews.
  Up to four photos per post.
- **Photos are handled properly.** They're turned upright using the
  camera's rotation tag, resized, and re-encoded, which also strips
  metadata such as GPS location.
- **Light formatting:** `**bold**`, `*italic*`, `` `code` ``,
  `[links](https://…)`, bare links, `#hashtags` and `@mentions`.
- **Reading:** a public feed, permalinks, tag pages, author pages,
  older/newer paging and an Atom feed at `/feed.xml`.
- **A handful of friends as authors.** There is no public sign-up. Any
  author can make a single-use invite link for a friend, switch an
  account off or back on, or make a password-reset link for someone who
  is locked out. There's no email to configure: you send the links
  yourself.
- **A live chat room for the authors** at `/chat`: messages appear
  instantly over a WebSocket, with who's-here-now, catch-up after a
  dropped connection, and the same light formatting as posts. The
  WebSocket server is hand-written in plain PHP (RFC 6455: handshake,
  framing, masking, fragmentation, ping/pong, close) on top of
  `stream_select()`, because practising that was the point. Without
  JavaScript it's an ordinary form.
- **Your music collection, streamed** at `/music`, for logged-in
  authors only. Copy your music into a folder on the server; a scan
  reads each file's own tags (ID3v1/v2, FLAC, Ogg Vorbis/Opus, MP4/M4A,
  WAV — with a small hand-written parser, no libraries) and cover art,
  falling back to Artist/Album/NN Title folder names. Browse albums,
  search, play an album or shuffle it; the player keeps going while you
  browse and works with phone lock-screen controls. Files are sent as
  they are, never converted, and nginx streams them once PHP has checked
  the login.
- **Security:** bcrypt passwords, login throttling, CSRF tokens on
  every form, a strict Content-Security-Policy, and no inline scripts or
  styles. Pages work without JavaScript; the little JS there is only
  adds previews and niceties.

All five goals above are done.

## Tech

LNSP stack, no framework:
- Linux
- nginx
- SQLite
- PHP 8.3

The app has no runtime dependencies. Composer is only for the dev tools
(PHPUnit, PHPStan, PHP-CS-Fixer).

```
public/index.php     the only PHP file the web server runs (front controller)
public/assets/       CSS and JS
src/                 the application (BroChat\ namespace)
templates/           plain-PHP views
migrations/          numbered SQL files, applied by `bin/brochat migrate`
bin/brochat          command-line admin tool
src/Chat/WebSocket/  the WebSocket server; src/Chat/ is the chat room on top of it
src/Music/           the tag reader and library scanner
deploy/, install.sh  nginx + PHP-FPM + systemd deployment for Ubuntu 24.04
tests/               PHPUnit unit and integration tests
```

## Hacking on it

```bash
composer install
cp config/brochat.example.ini config/brochat.ini
php bin/brochat migrate
php bin/brochat add-author yourname "Your Name"
composer serve          # then open http://localhost:8080
```

For the chat, run the WebSocket server in a second terminal, and set
`chat_url = "ws://localhost:8765"` in `config/brochat.ini`, because PHP's
built-in web server can't forward WebSockets the way nginx does:

```bash
composer chat
```

The chat server only accepts pages from `base_url`'s origin, so browse
to the same host name that `base_url` uses (`localhost`, not
`127.0.0.1`).

For music, point `music_dir` in `config/brochat.ini` at a folder of
music (leave `music_accel_prefix` empty, so PHP sends the files) and
run `php bin/brochat music-scan`.

`composer check` runs the code-style check, PHPStan and the tests, which
is what CI runs.

To install it on a server, see [INSTALL.md](INSTALL.md).

## Objective goals and Extra Credit
Most importantly, I want this to be usable from my phone. On my old blogs, I never posted ephemeral content because they were mostly set up to create long-form content. I want it to be as easy to send my nonsense photos and tweets to my own site as it is to the social media sites.

I want a private streaming channel of my punk rock music archive, if I can figure out how to do it without getting flagged or accidentally making it public in a way that violates copyright law.

Both happened: posting from the phone is one text box and a camera
button, and the music is only ever sent to someone who is logged in
(nginx refuses the files to everyone else).

## License

GPL-3.0-or-later; see [LICENSE](LICENSE).

# A WARNING

I called this project Bro Chat because I thought it was a funny name.
But, for the love of all that is holy, do not attempt to look at
`brochat.com`.  It is, as of 2025, a scam site; I have nothing to
do with that.
