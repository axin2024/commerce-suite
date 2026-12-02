<?php
$variant = is_string($_GET['review_variant'] ?? null) ? $_GET['review_variant'] : '';
$rating = is_string($_GET['review_rating'] ?? null) ? $_GET['review_rating'] : '';
$photos = ($_GET['review_photos'] ?? '') === '1';
$before = (int) (filter_var($_GET['review_before'] ?? null, FILTER_VALIDATE_INT) ?: 0);
$published = $app->publicProductReviews($catalogProduct, $variant, $rating, $photos, $before);
$reviewQuery = ['page' => 'product', 'product' => $catalogProduct['id']];
$reviewFilters = array_filter(['review_variant' => $variant, 'review_rating' => $rating, 'review_photos' => $photos ? '1' : '']);
$canReport = in_array($role, ['buyer', 'merchant'], true);
?>
<section class="panel product-editorial-detail" id="product-reviews" aria-labelledby="product-reviews-title">
    <h2 id="product-reviews-title">已购评价</h2>
    <p class="muted" data-public-review-totals>共 <?= e(array_sum($published['distribution'])) ?> 条 · 有图 <?= e($published['photos']) ?> 条</p>
    <?php if ($published['variants'] || $reviewFilters): ?>
        <ul class="review-scores" aria-label="评分分布">
            <?php foreach (array_reverse($published['distribution'], true) as $score => $count): ?>
                <li><?= e($score) ?> 星 <?= e($count) ?> 条</li>
            <?php endforeach; ?>
        </ul>
        <form class="review-filters" method="get" action="/#product-reviews">
            <?= field('page', 'product'), field('product', $catalogProduct['id']) ?>
            <label>购买规格
                <select name="review_variant">
                    <option value="">全部规格</option>
                    <?php foreach ($published['variants'] as $key => $option): ?>
                        <option value="<?= e($key) ?>"<?= $key === $variant ? ' selected' : '' ?>>
                            <?= e(implode(' · ', array_filter([$option['color'], $option['size'], $option['sku']], 'strlen'))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>评分
                <select name="review_rating">
                    <option value="">全部评分</option>
                    <option value="low"<?= $rating === 'low' ? ' selected' : '' ?>>低分（1–2 星）</option>
                    <?php for ($score = 5; $score >= 1; $score--): ?>
                        <option value="<?= e($score) ?>"<?= $rating === (string) $score ? ' selected' : '' ?>><?= e($score) ?> 星</option>
                    <?php endfor; ?>
                </select>
            </label>
            <label class="review-checkbox"><input type="checkbox" name="review_photos" value="1"<?= $photos ? ' checked' : '' ?>>只看有图</label>
            <button class="secondary">筛选评价</button>
        </form>
    <?php endif; ?>
    <?php if (!$published['reviews']): ?>
        <p class="muted"><?= $reviewFilters ? '当前筛选条件下没有评价。' : '暂无已购评价。' ?>
            <?php if ($reviewFilters): ?><a href="/?<?= e(http_build_query($reviewQuery)) ?>#product-reviews">清除筛选</a><?php endif; ?></p>
    <?php endif; ?>
    <?php foreach ($published['reviews'] as $review): ?>
        <article class="review-entry" id="review-<?= e($review['id']) ?>">
            <p><strong>匿名买家 · <?= e($review['rating']) ?> 星</strong> · 已购
                <span class="muted">· <?= e($review['created_at']) ?> UTC</span></p>
            <p class="muted">购买规格 <?= e(implode(' · ', array_filter([$review['color'], $review['size'], $review['sku']], 'strlen'))) ?></p>
            <p class="review-content"><?= e($review['body']) ?></p>
            <?php if ($review['images']): ?>
                <ul class="review-photos">
                    <?php foreach ($review['images'] as $photo): ?>
                        <li>
                            <?php $photoUrl = '/?page=review_image&image=' . $photo['id']; ?>
                            <a href="<?= e($photoUrl) ?>"><img src="<?= e($photoUrl) ?>" alt="晒单图片 <?= e($photo['position']) ?>" loading="lazy"></a>
                            <?php if ($canReport): require __DIR__ . '/review_report_form.php'; endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($review['reply_body'] !== null): ?>
                <blockquote class="review-reply">
                    <strong><?= e($review['shop_name']) ?> 回复</strong>
                    <span class="muted">· <?= e($review['reply_at']) ?> UTC</span>
                    <p class="review-content"><?= e($review['reply_body']) ?></p>
                </blockquote>
            <?php endif; ?>
            <?php if ($canReport): $photo = null; require __DIR__ . '/review_report_form.php'; endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($before > 0 || $published['next'] !== null): ?>
        <nav class="category-nav" aria-label="评价分页">
            <?php if ($before > 0): ?><a href="/?<?= e(http_build_query($reviewQuery + $reviewFilters)) ?>#product-reviews">回到第一页</a><?php endif; ?>
            <?php if ($published['next'] !== null): ?>
                <a rel="next" href="/?<?= e(http_build_query($reviewQuery + $reviewFilters + ['review_before' => $published['next']])) ?>#product-reviews">更早评价</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
