<?php
/**
 * @var \BroChat\View $this
 * @var list<\BroChat\Model\Post> $posts
 */
$updated = $posts !== [] ? max(array_map(static fn(\BroChat\Model\Post $p): string => $p->updatedAt, $posts)) : \BroChat\Clock::now();
echo '<?xml version="1.0" encoding="utf-8"?>', "\n";
?>
<feed xmlns="http://www.w3.org/2005/Atom">
    <title><?= $this->e($this->config->siteTitle) ?></title>
    <subtitle><?= $this->e($this->config->siteDescription) ?></subtitle>
    <id><?= $this->e($this->absoluteUrl('/')) ?></id>
    <link rel="alternate" type="text/html" href="<?= $this->e($this->absoluteUrl('/')) ?>"/>
    <link rel="self" type="application/atom+xml" href="<?= $this->e($this->absoluteUrl('/feed.xml')) ?>"/>
    <updated><?= $this->e($this->isoDate($updated)) ?></updated>
<?php foreach ($posts as $post): ?>
    <entry>
        <title><?= $this->e($this->excerpt($post->body, 80) ?: 'Photo') ?></title>
        <id><?= $this->e($this->absoluteUrl($this->postUrl($post))) ?></id>
        <link rel="alternate" type="text/html" href="<?= $this->e($this->absoluteUrl($this->postUrl($post))) ?>"/>
        <author><name><?= $this->e($post->authorDisplayName) ?></name></author>
        <published><?= $this->e($this->isoDate($post->createdAt)) ?></published>
        <updated><?= $this->e($this->isoDate($post->updatedAt)) ?></updated>
        <content type="html"><?= $this->e($this->feedContent($post)) ?></content>
    </entry>
<?php endforeach ?>
</feed>
