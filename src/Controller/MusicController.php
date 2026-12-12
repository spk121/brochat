<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Config;
use BroChat\Http\FileResponse;
use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Model\Track;
use BroChat\Repository\MusicRepository;
use BroChat\View;

/**
 * The music collection, for logged-in authors only: browsing, and the files themselves.
 */
final class MusicController extends Controller
{
    private const int PER_PAGE = 48;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly MusicRepository $music,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * Albums, or search results with ?q=.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->requireMusic();
        $query = trim($request->query('q'));
        if ($query !== '') {
            return $this->page('music', ['query' => $query, ...$this->music->search($query)], "Music: {$query}");
        }

        $page = $request->page();
        $albums = $this->music->albums(self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $more = count($albums) > self::PER_PAGE;

        return $this->page('music', [
            'query' => '',
            'albums' => array_slice($albums, 0, self::PER_PAGE),
            'tracks' => [],
            'albumCount' => $this->music->countAlbums(),
            'trackCount' => $this->music->countTracks(),
            'newerUrl' => $page > 1 ? ($page === 2 ? '/music' : '/music?page=' . ($page - 1)) : null,
            'olderUrl' => $more ? '/music?page=' . ($page + 1) : null,
        ], 'Music');
    }

    /**
     * @param array<string, string> $params
     */
    public function album(Request $request, array $params): Response
    {
        $this->requireMusic();
        $album = $this->music->album(self::id($params)) ?? throw HttpException::notFound('No such album.');

        return $this->page('music-album', ['album' => $album, 'tracks' => $this->music->tracks($album->id)], $album->title);
    }

    /**
     * The audio file itself.
     *
     * @param array<string, string> $params
     */
    public function file(Request $request, array $params): Response
    {
        $this->requireMusic();
        $track = $this->music->track(self::id($params)) ?? throw HttpException::notFound('No such track.');
        $path = $this->pathOf($track);

        $accel = null;
        if ($this->config->musicAccelPrefix !== '') {
            $accel = rtrim($this->config->musicAccelPrefix, '/') . '/'
                . implode('/', array_map(rawurlencode(...), explode('/', $track->path)));
        }
        // The bare type: canPlayType() wants the codecs parameter, Content-Type doesn't.
        $type = trim(explode(';', $track->mime)[0]);

        return FileResponse::create($request, $path, $type, $accel);
    }

    /**
     * @param array<string, string> $params
     */
    public function cover(Request $request, array $params): Response
    {
        $this->requireMusic();
        $path = $this->config->coverDir() . '/' . self::id($params) . '.jpg';
        if (!is_file($path)) {
            throw HttpException::notFound('No cover.');
        }

        return FileResponse::create($request, $path, 'image/jpeg', cacheControl: 'private, max-age=3600');
    }

    private function requireMusic(): void
    {
        $this->requireUser();
        if (!$this->config->musicEnabled()) {
            throw HttpException::notFound('There is no music collection on this site.');
        }
    }

    /**
     * Where a track's file is, refusing anything that resolves outside the music directory.
     */
    private function pathOf(Track $track): string
    {
        $root = realpath($this->config->musicDir);
        $path = realpath($this->config->musicDir . '/' . $track->path);
        if ($root === false || $path === false || !str_starts_with($path, $root . '/') || !is_file($path)) {
            throw HttpException::notFound('That file has gone. Run `brochat music-scan` to tidy the library.');
        }

        return $path;
    }

    /**
     * @param array<string, string> $params
     */
    private static function id(array $params): int
    {
        $id = $params['id'] ?? '';

        return ctype_digit($id) ? (int) $id : throw HttpException::notFound('Not found.');
    }
}
