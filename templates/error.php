<?php
/**
 * @var \BroChat\View $this
 * @var int $status
 * @var string $message
 */
?>
<section class="error-page">
    <h1><?= $status === 404 ? 'Not found' : 'Error ' . $status ?></h1>
    <?php if ($this->config->debug && $status >= 500): ?>
        <pre><?= $this->e($message) ?></pre>
    <?php else: ?>
        <p><?= $this->e($message) ?></p>
    <?php endif ?>
    <p><a href="/">Back to the front page</a></p>
</section>
