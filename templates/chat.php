<?php
/**
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\ChatMessage> $messages
 * @var string $text
 * @var list<string> $errors
 * @var int $maxLength
 * @var string $socketUrl
 * @var string $ticket
 */
$lastId = $messages === [] ? 0 : $messages[array_key_last($messages)]->id;
?>
<section class="chat" id="chat"
         data-socket-url="<?= $this->e($socketUrl) ?>"
         data-ticket="<?= $this->e($ticket) ?>"
         data-last-id="<?= $lastId ?>">
    <header class="chat-header">
        <h1>Chat</h1>
        <p class="chat-status muted" data-chat-status role="status">Reload to see new messages.</p>
    </header>

    <p class="chat-presence muted" data-chat-presence hidden></p>

    <ol class="chat-log" data-chat-log aria-live="polite">
        <?php foreach ($messages as $message): ?>
            <?= $this->render('partials/chat-message', ['message' => $message]) ?>
        <?php endforeach ?>
        <?php if ($messages === []): ?>
            <li class="chat-empty muted" data-chat-empty>Nobody has said anything yet.</li>
        <?php endif ?>
    </ol>

    <form class="chat-form" id="latest" method="post" action="/chat" data-chat-form>
        <?= $this->csrfField() ?>
        <?= $this->render('partials/errors', ['errors' => $errors]) ?>
        <label for="chat-text" class="visually-hidden">Message</label>
        <textarea id="chat-text" name="text" rows="2" maxlength="<?= $maxLength ?>" required
                  placeholder="Say something…" autofocus><?= $this->e($text) ?></textarea>
        <button type="submit" class="button">Send</button>
    </form>
    <p class="hint muted">Enter sends, Shift+Enter starts a new line. **bold**, *italic*, `code`, links and @mentions work.</p>
</section>
<script src="/assets/js/chat.js" defer></script>
