<?php
$before = max(0, (int) (filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT) ?: 0));
$notices = $app->buyerReviewNotices($id, $before);
$hasMore = count($notices) > 20;
if ($hasMore) {
    array_pop($notices);
}
$outcomes = ['upheld' => '维持原决定', 'restored' => '恢复公开', 'superseded' => '已有更新的决定'];
?>
<section class="panel">
    <h1>评价处置与申诉通知</h1>
    <p><a href="/?page=account">返回账户</a></p>
    <?php if (!$notices): ?><p class="muted">暂无评价处置通知。</p><?php endif; ?>
    <?php foreach ($notices as $notice): ?>
        <article class="review-entry">
            <h2><a href="/?page=write_review&amp;item=<?= e($notice['order_item_id']) ?>#decision-<?= e($notice['id']) ?>"><?= e($notice['name']) ?></a></h2>
            <p><?= $notice['image_id'] === null ? '评价' : '图片 #' . e($notice['image_id']) ?> · <?= $notice['new_state'] === 'hidden' ? '已隐藏' : '公开' ?>
                · <?= e($notice['created_at']) ?> UTC</p>
            <p class="review-content"><?= e($notice['reason']) ?></p>
            <?php if ($notice['resolution'] !== null): ?>
                <p>申诉结果 <?= e($outcomes[$notice['resolution']]) ?> · <?= e($notice['resolved_at']) ?> UTC</p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($before > 0 || $hasMore): ?>
        <nav class="category-nav" aria-label="评价通知分页">
            <?php if ($before > 0): ?><a href="/?page=review_notices">回到第一页</a><?php endif; ?>
            <?php if ($hasMore): ?><a rel="next" href="/?page=review_notices&amp;before=<?= e($notices[array_key_last($notices)]['id']) ?>">更早通知</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
