<?php require_once __DIR__ . '/catalog_media.php'; ?>
<ol class="product-detail-blocks" aria-label="正文内容">
    <?php foreach ($detailBlocks as $block): ?>
        <li data-detail-position="<?= e($block['position']) ?>">
            <?php if ($block['media_id'] !== null): ?>
                <?php renderProductPicture(['id' => $block['media_id']] + $block, $previewDetailMedia, $enableDetailZoom); ?>
            <?php endif; ?>
            <?php if ($block['description'] !== ''): ?><p class="product-detail-description"><?= e($block['description']) ?></p><?php endif; ?>
        </li>
    <?php endforeach; ?>
</ol>
