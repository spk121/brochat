<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\User $resetUser
 * @var list<string> $errors
 */
?>
<form class="narrow" method="post">
    <h1>New password</h1>
    <p>Choose a new password for <strong><?= $this->e($resetUser->username) ?></strong>.</p>
    <?= $this->csrfField() ?>
    <?= $this->render('partials/errors', ['errors' => $errors]) ?>
    <?= $this->render('partials/new-password', []) ?>
    <button type="submit" class="button">Save password</button>
</form>
