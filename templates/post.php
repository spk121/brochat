<?php
/**
 * @var \BroChat\View $this
 * @var \BroChat\Model\Post $post
 */
?>
<?= $this->render('partials/post', ['post' => $post, 'permalink' => true]) ?>
