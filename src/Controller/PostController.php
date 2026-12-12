<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Config;
use BroChat\Content\PhotoException;
use BroChat\Content\PhotoProcessor;
use BroChat\Content\PostFormatter;
use BroChat\Content\ProcessedPhoto;
use BroChat\Content\Slugger;
use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Model\Photo;
use BroChat\Model\Post;
use BroChat\Model\User;
use BroChat\Repository\PostRepository;
use BroChat\View;

final class PostController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly PostRepository $posts,
        private readonly PhotoProcessor $photos,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $post = $this->findPost($params['slug']);

        return $this->page('post', [
            'post' => $post,
            'description' => PostFormatter::excerpt($post->body, 160),
        ], PostFormatter::excerpt($post->body, 60) ?: 'Photo');
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        $this->requireUser();

        return $this->compose();
    }

    /**
     * @param array<string, string> $params
     */
    public function store(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $body = trim($request->input('body'));
        $uploads = $request->uploadedFiles('photos');

        $errors = $this->validate($body, count($uploads));
        $processed = $errors === [] ? $this->processUploads($uploads, $errors) : [];
        if ($errors !== []) {
            $this->photos->deleteFiles(...self::filesOf($processed));

            return $this->compose($body, $errors);
        }

        try {
            $post = $this->posts->create($user->id, Slugger::slugify($body), $body, PostFormatter::extractTags($body), $processed);
        } catch (\Throwable $e) {
            $this->photos->deleteFiles(...self::filesOf($processed));
            throw $e;
        }

        return $this->redirect($this->view->postUrl($post), 'Posted.');
    }

    /**
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        $post = $this->findOwnPost($params['slug'], $this->requireUser());

        return $this->editForm($post, $post->body);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $post = $this->findOwnPost($params['slug'], $this->requireUser());
        $body = trim($request->input('body'));
        $uploads = $request->uploadedFiles('photos');

        $ownPhotoIds = array_map(static fn(Photo $p): int => $p->id, $post->photos);
        $removeIds = array_values(array_intersect($ownPhotoIds, array_map(intval(...), $request->inputList('remove_photos'))));
        $altTexts = [];
        foreach ($request->inputMap('alt') as $id => $alt) {
            $altTexts[(int) $id] = mb_substr(trim($alt), 0, 300);
        }
        $photoCount = count($post->photos) - count($removeIds) + count($uploads);

        $errors = $this->validate($body, $photoCount);
        $processed = $errors === [] ? $this->processUploads($uploads, $errors) : [];
        if ($errors !== []) {
            $this->photos->deleteFiles(...self::filesOf($processed));

            return $this->editForm($post, $body, $errors, $altTexts, $removeIds);
        }

        try {
            $removed = $this->posts->update($post, $body, PostFormatter::extractTags($body), $processed, $removeIds, $altTexts);
        } catch (\Throwable $e) {
            $this->photos->deleteFiles(...self::filesOf($processed));
            throw $e;
        }
        $this->photos->deleteFiles(...self::filesOf($removed));

        return $this->redirect($this->view->postUrl($post), 'Saved.');
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $post = $this->findOwnPost($params['slug'], $this->requireUser());
        $this->photos->deleteFiles(...self::filesOf($this->posts->delete($post)));

        return $this->redirect('/', 'Deleted.');
    }

    /**
     * @param list<string> $errors
     */
    private function compose(string $body = '', array $errors = []): Response
    {
        return $this->page('compose', [
            'body' => $body,
            'errors' => $errors,
            'maxLength' => $this->config->postMaxLength,
            'maxPhotos' => PhotoProcessor::MAX_PHOTOS_PER_POST,
        ], 'Write', $errors === [] ? 200 : 422);
    }

    /**
     * @param list<string> $errors
     * @param array<int, string> $altTexts photo descriptions as submitted, by photo id
     * @param list<int> $removeIds photos ticked for removal
     */
    private function editForm(Post $post, string $body, array $errors = [], array $altTexts = [], array $removeIds = []): Response
    {
        return $this->page('edit', [
            'post' => $post,
            'body' => $body,
            'errors' => $errors,
            'altTexts' => $altTexts,
            'removeIds' => $removeIds,
            'maxLength' => $this->config->postMaxLength,
            'maxPhotos' => PhotoProcessor::MAX_PHOTOS_PER_POST,
        ], 'Edit post', $errors === [] ? 200 : 422);
    }

    /**
     * @return list<string>
     */
    private function validate(string $body, int $photoCount): array
    {
        $errors = [];
        if ($body === '' && $photoCount === 0) {
            $errors[] = 'Write something or add a photo.';
        }
        if (mb_strlen($body) > $this->config->postMaxLength) {
            $errors[] = "Posts can be at most {$this->config->postMaxLength} characters.";
        }
        if ($photoCount > PhotoProcessor::MAX_PHOTOS_PER_POST) {
            $errors[] = 'A post can have at most ' . PhotoProcessor::MAX_PHOTOS_PER_POST . ' photos.';
        }

        return $errors;
    }

    /**
     * @param list<array{name: string, tmp_name: string, error: int, size: int}> $uploads
     * @param list<string> $errors problems are appended here
     * @return list<ProcessedPhoto>
     */
    private function processUploads(array $uploads, array &$errors): array
    {
        $processed = [];
        foreach ($uploads as $upload) {
            $label = $upload['name'] !== '' ? $upload['name'] : 'A photo';
            if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE) {
                $errors[] = "{$label}: that file is too large.";
                continue;
            }
            if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
                $errors[] = "{$label}: the upload failed. Try again.";
                continue;
            }
            try {
                $processed[] = $this->photos->process($upload['tmp_name']);
            } catch (PhotoException $e) {
                $errors[] = "{$label}: {$e->getMessage()}";
            }
        }

        return $processed;
    }

    private function findPost(string $slug): Post
    {
        return $this->posts->findBySlug($slug) ?? throw HttpException::notFound('No such post.');
    }

    private function findOwnPost(string $slug, User $user): Post
    {
        $post = $this->findPost($slug);
        if ($post->userId !== $user->id) {
            throw HttpException::forbidden('You can only change your own posts.');
        }

        return $post;
    }

    /**
     * @param list<ProcessedPhoto|Photo> $photos
     * @return list<string>
     */
    private static function filesOf(array $photos): array
    {
        $files = [];
        foreach ($photos as $photo) {
            array_push($files, $photo->filename, $photo->thumbnail);
        }

        return $files;
    }
}
