<?php
$renderAttributeInput = static function (array $definition, string $name, string $value, bool $invalid): void {
    if ($definition['type'] === 'enum'): ?>
        <select name="<?= e($name) ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>>
            <option value="">请选择</option>
            <?php foreach ($definition['options'] as $option): ?>
                <option value="<?= e($option) ?>"<?= $option === $value ? ' selected' : '' ?>><?= e($option) ?></option>
            <?php endforeach; ?>
        </select>
    <?php else: ?>
        <input name="<?= e($name) ?>" value="<?= e($value) ?>" maxlength="600"
            <?= $definition['type'] === 'length' ? ' inputmode="decimal"' : '' ?>
            <?= $definition['type'] === 'composition' ? ' placeholder="棉:80, 麻:20"' : '' ?><?= $invalid ? ' aria-invalid="true"' : '' ?>>
    <?php endif;
};
$categoryId = (int) $fieldTemplate['category_id'];
$selectedForRetry = ($retry['category'] ?? null) === $categoryId ? $retry : [];
$snapshotValues = ($product['category_id'] ?? null) === $categoryId
    ? $app->catalogAttributeEditValues((int) $product['latest_id'], $fieldTemplate)
    : ['defaults' => [], 'overrides' => []];
$names = 'attributes[' . $categoryId . ']';
$hasFields = (bool) $fieldTemplate['fields'];
?>
<fieldset data-catalog-attributes="<?= e($categoryId) ?>"<?= $hasFields ? '' : ' data-catalog-empty hidden' ?>>
    <?php if ($hasFields): ?>
        <legend><?= e($categoryNames[$categoryId]) ?>参数 · v<?= e($fieldTemplate['version']) ?></legend>
        <p class="muted">同系列新规格继承已发布的系列默认。填写规格值可覆盖默认。此处填写的新系列默认在审核通过后生效。</p>
    <?php endif; ?>
    <?= field($names . '[template]', $fieldTemplate['id']) ?>
        <?php foreach ($fieldTemplate['fields'] as $definition):
            $key = $definition['key'];
            $invalid = ($selectedForRetry['field'] ?? null) === $key;
            $label = $definition['label'] . ($definition['unit'] ? '（' . $definition['unit'] . '）' : '');
            ?>
            <div class="record">
                <strong><?= e($label) ?><?= $definition['required'] ? ' · 必填' : '' ?></strong>
                <?php if (isset($snapshotValues['defaults'][$key])): ?>
                    <small class="muted">上次提交的默认值 <?= e($snapshotValues['defaults'][$key]) ?></small>
                <?php endif; ?>
                <div class="inputs">
                    <label><?= e($label) ?> · 新系列默认
                        <?php $renderAttributeInput($definition, $names . '[defaults][' . $key . ']',
                            (string) ($selectedForRetry['input']['defaults'][$key] ?? ''), $invalid); ?>
                    </label>
                    <label><?= e($label) ?> · 此规格覆盖
                        <?php $renderAttributeInput($definition, $names . '[overrides][' . $key . ']',
                            (string) ($selectedForRetry['input']['overrides'][$key] ?? $snapshotValues['overrides'][$key] ?? ''), $invalid); ?>
                    </label>
                </div>
                <div class="inline">
                    <label class="inline"><input type="checkbox" name="<?= e($names . '[clear_defaults][' . $key . ']') ?>" value="1"
                        <?= ($selectedForRetry['input']['clear_defaults'][$key] ?? '') === '1' ? ' checked' : '' ?>>清除系列默认</label>
                    <label class="inline"><input type="checkbox" name="<?= e($names . '[clear_overrides][' . $key . ']') ?>" value="1"
                        <?= ($selectedForRetry['input']['clear_overrides'][$key] ?? '') === '1' ? ' checked' : '' ?>>此规格改用默认</label>
                </div>
            </div>
        <?php endforeach; ?>
</fieldset>
