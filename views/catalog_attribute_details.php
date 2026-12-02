<?php if ($attributeDetails['fields']): ?>
    <?php if ($attributeDetails['version'] !== null): ?>
        <p class="muted">类目模板 v<?= e($attributeDetails['version']) ?></p>
    <?php endif; ?>
    <dl class="product-facts">
        <?php foreach ($attributeDetails['fields'] as $attribute): ?>
            <div><dt><?= e($attribute['label']) ?></dt>
                <dd><?= $attribute['value'] === null ? '待补' : e($attribute['value'] . ($attribute['unit'] !== '' ? ' ' . $attribute['unit'] : '')) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <?php if ($attributeDetails['pending']): ?><p class="muted"><?= e(implode('；', $attributeDetails['pending'])) ?></p><?php endif; ?>
<?php endif; ?>
