<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\ChatMessage $message
 */
?>
<li class="chat-message<?= $this->user?->id === $message->userId ? ' mine' : '' ?>" data-id="<?= $message->id ?>">
    <a class="chat-author" href="<?= $this->e($this->authorUrl($message->username)) ?>"><?= $this->e($message->displayName) ?></a>
    <time class="muted" datetime="<?= $this->e($this->isoDate($message->createdAt)) ?>"><?= $this->e($this->chatTime($message->createdAt)) ?></time>
    <div class="chat-body"><?= $this->formatted($message->body) ?></div>
</li>
