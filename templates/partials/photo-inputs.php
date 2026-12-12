<?php
/**
 * Two ways to add photos: the camera, or the phone's photo library.
 * Both inputs post to photos[], which PHP merges into one list.
 *
 * @var \BroChat\View $this
 * @var int $maxPhotos
 */
?>
<div class="photo-inputs">
    <label class="button secondary">
        📷 Take photo
        <input type="file" name="photos[]" accept="image/*" capture="environment" class="visually-hidden" data-preview>
    </label>
    <label class="button secondary">
        🖼️ Choose photos
        <input type="file" name="photos[]" accept="image/jpeg,image/png,image/gif,image/webp,image/*" multiple class="visually-hidden" data-preview>
    </label>
    <span class="muted">Up to <?= $maxPhotos ?></span>
</div>
<div class="photo-preview" data-preview-target></div>
