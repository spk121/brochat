<?php
/**
 * @var \BroChat\View $this
 * @var string $body
 * @var list<string> $errors
 * @var int $maxLength
 * @var int $maxPhotos
 */
?>
<form class="compose" method="post" action="/write" enctype="multipart/form-data">
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $errors]) ?>

    <label for="body" class="visually-hidden">What’s happening?</label>
    <textarea id="body" name="body" rows="5" maxlength="<?= $maxLength ?>"
              placeholder="What’s happening?" autofocus data-counter><?= $this->e($body) ?></textarea>

    <?= $this->render('partials/photo-inputs', ['maxPhotos' => $maxPhotos]) ?>

    <div class="form-actions">
        <span class="muted counter" data-counter-output></span>
        <button type="submit" class="button">Post</button>
    </div>
    <p class="hint muted">**bold**, *italic*, `code`, [links](https://example.com), #tags and @mentions work.</p>
</form>
