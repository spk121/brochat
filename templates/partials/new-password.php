<?php
/**
 * @var \BroChat\View $this
 */
$min = \BroChat\Repository\UserRepository::MIN_PASSWORD_LENGTH;
?>
<label>New password <span class="muted">(at least <?= $min ?> characters)</span>
    <input type="password" name="password" required minlength="<?= $min ?>" maxlength="72" autocomplete="new-password">
</label>
<label>New password again
    <input type="password" name="password_confirm" required minlength="<?= $min ?>" autocomplete="new-password">
</label>
