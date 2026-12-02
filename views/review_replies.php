<?php
$before = max(0, (int) (filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT) ?: 0));
$reviews = $app->merchantPublicReviews($id, $before);
$hasMore = count($reviews) > 20;
if ($hasMore) {
    array_pop($reviews);
}
?>
<section class="panel">
    <h1>店铺评价</h1>
    <?php if (!$reviews): ?><p class="muted">暂无可回复的公开评价。</p><?php endif; ?>
    <?php foreach ($reviews as $review): ?>
        <article class="review-entry" id="review-<?= e($review['id']) ?>">
            <h2><?= e($review['name']) ?> · <?= e($review['rating']) ?> 星</h2>
            <p class="muted"><?= e(implode(' · ', array_filter([$review['color'], $review['size'], $review['sku']], 'strlen'))) ?>
                · <?= e($review['created_at']) ?> UTC</p>
            <p class="review-content"><?= e($review['body']) ?></p>
            <?php form('review_reply');
            echo field('review', $review['id']), field('version', $review['reply_version']), field('before', $before); ?>
            <label>店铺回复<textarea name="body" maxlength="1200" required><?= e($review['reply_body'] ?? '') ?></textarea></label>
            <button class="secondary"><?= $review['reply_version'] ? '更新回复' : '发布回复' ?></button>
            </form>
        </article>
    <?php endforeach; ?>
    <?php if ($before > 0 || $hasMore): ?>
        <nav class="category-nav" aria-label="店铺评价分页">
            <?php if ($before > 0): ?><a href="/?page=review_replies">回到第一页</a><?php endif; ?>
            <?php if ($hasMore): ?><a rel="next" href="/?page=review_replies&amp;before=<?= e($reviews[array_key_last($reviews)]['id']) ?>">更早评价</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
