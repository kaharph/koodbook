<?php
/**
 * "New post" dialog shown on pages that do not already have the inline composer.
 * Included from the footer for signed-in users outside the feed.
 */
if (empty($user)) return;

$modalCategories = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name')->fetchAll();
$modalTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id GROUP BY t.id ORDER BY cnt DESC LIMIT 12')->fetchAll();

$categories = $modalCategories;
$popularTags = $modalTags;
?>
<dialog class="composer-modal" id="composer-modal" aria-labelledby="composer-modal-title">
    <div class="composer-modal-inner">
        <div class="composer-modal-head">
            <h2 id="composer-modal-title">New post</h2>
            <button class="composer-modal-close" type="button" data-compose-close aria-label="Close new post dialog" title="Close"><?= icon('close') ?></button>
        </div>
        <?php require __DIR__ . '/composer_form.php'; ?>
    </div>
</dialog>
