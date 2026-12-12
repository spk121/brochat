<?php
/**
 * @var \BroChat\View $this
 * @var string $displayName
 * @var string $bio
 * @var list<string> $errors
 * @var list<string> $passwordErrors
 */
?>
<h1>Your account</h1>
<p class="muted">
    Logged in as <strong>@<?= $this->e($this->user?->username) ?></strong>.
    <a href="<?= $this->e($this->authorUrl((string) $this->user?->username)) ?>">Your posts</a>
</p>

<form class="narrow" method="post" action="/account">
    <h2>Profile</h2>
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $errors]) ?>
    <label>Display name
        <input type="text" name="display_name" value="<?= $this->e($displayName) ?>" required maxlength="50">
    </label>
    <label>Bio
        <textarea name="bio" rows="3" maxlength="500"><?= $this->e($bio) ?></textarea>
    </label>
    <button type="submit" class="button">Save profile</button>
</form>

<form class="narrow" method="post" action="/account/password">
    <h2>Password</h2>
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $passwordErrors]) ?>
    <label>Current password
        <input type="password" name="current_password" required autocomplete="current-password">
    </label>
    <?= $this->render('partials/new-password', []) ?>
    <button type="submit" class="button">Change password</button>
</form>
