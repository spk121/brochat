<?php
/**
 * @var \BroChat\View $this
 * @var list<string> $errors
 */
?>
<?php if ($errors !== []): ?>
    <ul class="errors" role="alert">
        <?php foreach ($errors as $error): ?>
            <li><?= $this->e($error) ?></li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
