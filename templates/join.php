<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\Invite $invite
 * @var string $username
 * @var string $displayName
 * @var list<string> $errors
 */
?>
<form class="narrow" method="post">
    <h1>Join <?= $this->e($this->config->siteTitle) ?></h1>
    <?php if ($invite->createdByUsername !== null): ?>
        <p><?= $this->e($invite->createdByUsername) ?> invited you to post here.</p>
    <?php endif ?>
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $errors]) ?>
    <label>Username <span class="muted">(letters, digits and _; used for @mentions)</span>
        <input type="text" name="username" value="<?= $this->e($username) ?>" required pattern="[A-Za-z0-9_]{2,30}"
               autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false">
    </label>
    <label>Display name
        <input type="text" name="display_name" value="<?= $this->e($displayName) ?>" required maxlength="50" autocomplete="name">
    </label>
    <?= $this->render('partials/new-password', []) ?>
    <button type="submit" class="button">Create account</button>
</form>
