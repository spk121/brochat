<?php
/**
 * @var \BroChat\View $this
 * @var string $next
 * @var string $username
 * @var string $error
 */
?>
<form class="narrow" method="post" action="/login">
    <h1>Log in</h1>
    <?= $this->csrfField() ?>
    <input type="hidden" name="next" value="<?= $this->e($next) ?>">
    <?php if ($error !== ''): ?>
        <p class="errors" role="alert"><?= $this->e($error) ?></p>
    <?php endif ?>
    <label>Username
        <input type="text" name="username" value="<?= $this->e($username) ?>" required
               autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false">
    </label>
    <label>Password
        <input type="password" name="password" required autocomplete="current-password">
    </label>
    <button type="submit" class="button">Log in</button>
    <p class="hint muted">Forgot your password? Any other author can make you a reset link from their Authors page.</p>
</form>
