<?php
/**
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\User> $authors
 * @var list<\BroChat\Model\Invite> $invites
 * @var ?array{label: string, url: string, hint: string} $newLink
 * @var int $inviteDays
 */
?>
<h1>Authors</h1>
<p class="muted">Everyone here can post, invite friends, and switch accounts off or on. Play nice.</p>

<?php if ($newLink !== null): ?>
    <section class="new-link" role="status">
        <h2><?= $this->e($newLink['label']) ?></h2>
        <p><?= $this->e($newLink['hint']) ?> You won’t be able to see it again after leaving this page.</p>
        <div class="copy-row">
            <input type="text" readonly value="<?= $this->e($newLink['url']) ?>" id="new-link" data-select-on-focus>
            <button type="button" class="button" data-copy="#new-link">Copy</button>
        </div>
    </section>
<?php endif ?>

<table class="authors">
    <thead><tr><th>Author</th><th>Last login</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($authors as $author): ?>
        <tr class="<?= $author->isActive ? '' : 'inactive' ?>">
            <td>
                <a href="<?= $this->e($this->authorUrl($author->username)) ?>"><?= $this->e($author->displayName) ?></a>
                <span class="muted">@<?= $this->e($author->username) ?></span>
                <?php if (!$author->isActive): ?><span class="badge">switched off</span><?php endif ?>
            </td>
            <td class="muted"><?= $author->lastLoginAt !== null ? $this->e($this->date($author->lastLoginAt)) : 'never' ?></td>
            <td class="actions">
                <?php if ($author->id !== $this->user?->id): ?>
                    <form method="post" action="/authors/<?= $this->e(rawurlencode($author->username)) ?>/reset-link">
                        <?= $this->csrfField() ?>
                        <button type="submit" class="link">Password link</button>
                    </form>
                    <?php if ($author->isActive): ?>
                        <form method="post" action="/authors/<?= $this->e(rawurlencode($author->username)) ?>/deactivate"
                              data-confirm="Switch off <?= $this->e($author->displayName) ?>? They won’t be able to log in or post.">
                            <?= $this->csrfField() ?>
                            <button type="submit" class="link danger">Switch off</button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/authors/<?= $this->e(rawurlencode($author->username)) ?>/activate">
                            <?= $this->csrfField() ?>
                            <button type="submit" class="link">Switch on</button>
                        </form>
                    <?php endif ?>
                <?php else: ?>
                    <span class="muted">you</span>
                <?php endif ?>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>

<section>
    <h2>Invite a friend</h2>
    <form class="inline-form" method="post" action="/authors/invite">
        <?= $this->csrfField() ?>
        <label class="grow">Who’s it for? <span class="muted">(just a note for the list)</span>
            <input type="text" name="note" maxlength="100" placeholder="e.g. Dave from band practice">
        </label>
        <button type="submit" class="button">Make invite link</button>
    </form>

    <?php if ($invites !== []): ?>
        <h3>Unused invites</h3>
        <ul class="invites">
            <?php foreach ($invites as $invite): ?>
                <li>
                    <?= $this->e($invite->note !== '' ? $invite->note : 'Invite') ?>
                    <span class="muted">
                        by <?= $this->e($invite->createdByUsername ?? 'someone') ?>,
                        expires <?= $this->e($this->date($invite->expiresAt)) ?>
                    </span>
                    <form method="post" action="/invites/<?= $invite->id ?>/revoke">
                        <?= $this->csrfField() ?>
                        <button type="submit" class="link danger">Cancel</button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
