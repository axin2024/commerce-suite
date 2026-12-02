<?php require_once __DIR__ . '/catalog_media.php'; ?>
<section class="panel" id="storefront-review">
    <h2>店面发布审核</h2>
    <?php $pendingStorefronts = $app->pendingStorefronts($id); ?>
    <?php if (!$pendingStorefronts): ?><p class="muted">暂无待审核店面。</p><?php endif; ?>
    <?php foreach ($pendingStorefronts as $proposal): ?>
        <div class="storefront-review record">
            <div>
                <strong><?= e($proposal['title']) ?> · 版本 #<?= e($proposal['id']) ?></strong>
                <p><?= e($proposal['registry_name']) ?> · /s/<?= e($proposal['slug']) ?></p>
            </div>
            <?php
            $comparison = $app->storefrontReviewComparison($id, (int) $proposal['id']);
            if (!$comparison): ?>
                <p role="status">该版本的审核状态已变化，请刷新列表。</p>
            <?php else:
            form('storefront_review'); echo field('revision', $proposal['id']);
            $canReview = true;
            require __DIR__ . '/catalog_review_comparison.php'; ?>
            <label>审核意见<input name="reason" maxlength="250"></label>
            <button name="decision" value="approve">审核并发布</button>
            <button class="secondary" name="decision" value="reject">拒绝发布</button>
            <button class="secondary" name="decision" value="supplement">要求补件</button></form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
