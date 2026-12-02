<?php
$renderDetailRow = static function (array $block, int|string $index) use ($galleryAssets): void {
    $prefix = 'detail_blocks[' . $index . ']';
    $mediaId = $block['media_id'] ?? null;
    ?>
    <fieldset class="product-detail-edit-block" data-detail-block>
        <legend data-detail-legend>正文内容<?= is_int($index) ? ' ' . e($index + 1) : '' ?></legend>
        <div class="inline product-detail-edit-controls" data-detail-controls hidden>
            <button class="secondary" type="button" data-detail-drag draggable="true" tabindex="-1" aria-hidden="true">拖动</button>
            <button class="secondary" type="button" data-detail-move="up">上移</button>
            <button class="secondary" type="button" data-detail-move="down">下移</button>
            <button class="secondary" type="button" data-detail-remove>移除</button>
        </div>
        <div class="inputs">
            <label>详情图片<select name="<?= e($prefix) ?>[media_id]"><option value="">仅文字</option>
                <?php foreach ($galleryAssets as $option):
                    $selected = $mediaId === $option['id'];
                    if (!$selected && $option['withdrawn_at'] !== null) { continue; } ?>
                    <option value="<?= e($option['id']) ?>"<?= $selected ? ' selected' : '' ?>><?= e($option['alt']) ?> · #<?= e($option['id']) ?><?= $option['withdrawn_at'] ? ' · 已撤回' : '' ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>图片替代说明<input name="<?= e($prefix) ?>[alt]" value="<?= e($block['alt'] ?? '') ?>" maxlength="160"
                placeholder="留空时沿用素材库的说明"></label>
        </div>
        <label>正文说明<textarea name="<?= e($prefix) ?>[description]" rows="3" maxlength="1200"><?= e($block['description'] ?? '') ?></textarea></label>
    </fieldset>
    <?php
};
?>
<details data-detail-editor data-detail-limit="<?= e(Commerce::PRODUCT_DETAIL_BLOCKS) ?>"<?= $detailRows ? ' open' : '' ?>>
    <summary>图文详情正文</summary>
    <?= field('detail_editor', 1) ?>
    <p class="muted">最多 8 项。添加图片或文字，可拖动排序，也可用上移和下移调整。</p>
    <div data-detail-list>
        <?php foreach ($detailRows ?: [[]] as $index => $block) { $renderDetailRow($block, $index); } ?>
    </div>
    <template data-detail-template><?php $renderDetailRow([], 'INDEX'); ?></template>
    <button class="secondary" type="button" data-detail-add hidden>添加图文内容</button>
    <p role="status" data-detail-status></p>
</details>
