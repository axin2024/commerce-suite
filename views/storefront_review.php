<?php require_once __DIR__ . '/catalog_media.php'; ?>
<section class="panel" id="storefront-review">
    <h2>店面发布审核</h2>
    <?php $pendingStorefronts = $app->pendingStorefronts($id); ?>
    <?php if (!$pendingStorefronts): ?><p class="muted">暂无待审核店面。</p><?php endif; ?>
    <?php foreach ($pendingStorefronts as $proposal): ?>
        <div class="storefront-review record">
            <?php if ($proposal['cover_id']): ?><img src="<?= e(storefrontMediaUrl((int) $proposal['cover_id'], true)) ?>" width="120" height="90" alt="<?= e($proposal['cover_alt']) ?>" loading="lazy"><?php endif; ?>
            <div>
                <strong><?= e($proposal['title']) ?> · 版本 #<?= e($proposal['id']) ?></strong>
                <p><?= e($proposal['registry_name']) ?> · /s/<?= e($proposal['slug']) ?></p>
                <p><?= e($proposal['description']) ?></p>
                <?php foreach (json_decode($proposal['sections'], true, 512, JSON_THROW_ON_ERROR) as $section): ?>
                    <p><?= e($section['name']) ?> · <?= count($section['products']) ?> 件商品</p>
                <?php endforeach; ?>
            </div>
            <?php form('storefront_review'); echo field('revision', $proposal['id']); ?>
            <label>审核意见<input name="reason" maxlength="250"></label>
            <button name="decision" value="approve">审核并发布</button>
            <button class="secondary" name="decision" value="reject">拒绝发布</button></form>
        </div>
    <?php endforeach; ?>
</section>
