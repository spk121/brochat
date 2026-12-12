<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\Post $post
 * @var string $body
 * @var list<string> $errors
 * @var array<int, string> $altTexts
 * @var list<int> $removeIds
 * @var int $maxLength
 * @var int $maxPhotos
 */
?>
<h1>Edit post</h1>
<form class="compose" method="post" action="<?= $this->e($this->postUrl($post)) ?>/edit" enctype="multipart/form-data">
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $errors]) ?>

    <label for="body" class="visually-hidden">Post text</label>
    <textarea id="body" name="body" rows="6" maxlength="<?= $maxLength ?>" data-counter><?= $this->e($body) ?></textarea>

    <?php if ($post->photos !== []): ?>
        <fieldset class="edit-photos">
            <legend>Photos</legend>
            <?php foreach ($post->photos as $photo): ?>
                <div class="edit-photo">
                    <img src="<?= $this->e($this->mediaUrl($photo->thumbnail)) ?>" alt="">
                    <div>
                        <label>
                            Description (for screen readers)
                            <input type="text" name="alt[<?= $photo->id ?>]" value="<?= $this->e($altTexts[$photo->id] ?? $photo->altText) ?>" maxlength="300">
                        </label>
                        <label class="checkbox">
                            <input type="checkbox" name="remove_photos[]" value="<?= $photo->id ?>"<?= in_array($photo->id, $removeIds, true) ? ' checked' : '' ?>> Remove this photo
                        </label>
                    </div>
                </div>
            <?php endforeach ?>
        </fieldset>
    <?php endif ?>

    <?= $this->render('partials/photo-inputs', ['maxPhotos' => $maxPhotos]) ?>

    <div class="form-actions">
        <span class="muted counter" data-counter-output></span>
        <a href="<?= $this->e($this->postUrl($post)) ?>">Cancel</a>
        <button type="submit" class="button">Save</button>
    </div>
</form>
