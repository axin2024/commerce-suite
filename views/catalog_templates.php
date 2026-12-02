<?php
$templateCategories = $app->categories();
$templateCategoryId = filter_var($_GET['template_category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$templateCategory = array_column($templateCategories, 'name', 'id')[$templateCategoryId] ?? null;
$templateDraft = filter_var($_GET['template_draft'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$templatePreview = null;
$templateStatus = $templateCategory !== null ? $app->categoryTemplateStatus((int) $user['id'], $templateCategoryId) : null;
$templatePreviewError = null;
if ($templateCategory !== null && $templateDraft) {
    try {
        $templatePreview = $app->categoryTemplatePreview((int) $user['id'], $templateCategoryId, $templateDraft);
    } catch (RuleViolation $error) {
        $templatePreviewError = $error->getMessage();
    }
}
?>
<section class="panel" id="category-templates">
    <h2>类目属性模板</h2>
    <form method="get" action="/#category-templates" class="inline">
        <?= field('page', 'platform') ?>
        <label>选择叶子类目<select name="template_category" required>
            <option value="">请选择</option>
            <?php foreach ($templateCategories as $option): ?>
                <option value="<?= e($option['id']) ?>"<?= $templateCategoryId === $option['id'] ? ' selected' : '' ?>><?= e($option['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button>打开模板</button>
    </form>
    <?php if ($templateCategory !== null):
        $currentTemplate = $templateStatus['template'] ?? null;
        $templateFields = $templatePreview['template']['fields'] ?? $currentTemplate['fields'] ?? Commerce::categoryTemplateExample($templateCategory);
        $baseVersion = (int) ($currentTemplate['version'] ?? 0);
        ?>
        <p><?= e($templateCategory) ?>（类目 #<?= e($templateCategoryId) ?>） · <?= $currentTemplate ? '适用版本 v' . e($baseVersion) : '尚未发布模板' ?></p>
        <?php if ($templatePreviewError): ?><p role="alert"><?= e($templatePreviewError) ?></p><?php endif; ?>
        <?php foreach ([$templateStatus, $templatePreview] as $draftIndex => $impact): if (!$impact) { continue; } ?>
            <div class="panel">
                <h3><?= $draftIndex ? '发布前预览' : '现行模板待补' ?></h3>
                <p><?= $draftIndex ? '受影响在售规格' : '已核对在售规格' ?> <?= e($impact['affected']) ?> 个 · 待确认或补充 <?= count($impact['needs_attention']) ?> 个</p>
                <?php if ($impact['needs_attention']): ?>
                    <details<?= $draftIndex ? ' open' : '' ?>><summary>查看待补清单</summary>
                        <ul><?php foreach ($impact['needs_attention'] as $entry): ?>
                            <li><a href="<?= e('/?page=product&product=' . $entry['id']) ?>"><?= e($entry['sku'] . ' · ' . $entry['name']) ?></a>
                                · <?= e(implode('；', $entry['problems'])) ?></li>
                        <?php endforeach; ?></ul>
                    </details>
                <?php endif; ?>
                <?php if ($draftIndex):
                    form('catalog_template_publish');
                    echo field('category', $templateCategoryId), field('draft', $templateDraft); ?>
                    <button>确认发布模板</button></form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php form('catalog_template_preview'); echo field('category', $templateCategoryId), field('base', $baseVersion); ?>
        <h3>编辑属性</h3>
        <p class="muted">新增字段时填写唯一编号。枚举选项用逗号分开。清空编号与名称可移除字段。</p>
        <?php for ($index = 0; $index < 16; $index++):
            $definition = $templateFields[$index] ?? [];
            $name = 'fields[' . $index . ']';
            ?>
            <details class="record"<?= $definition ? ' open' : '' ?>>
                <summary><?= e($definition['label'] ?? '新增属性 ' . ($index + 1)) ?></summary>
                <div class="inputs">
                    <label>编号<input name="<?= e($name) ?>[key]" maxlength="32" value="<?= e($definition['key'] ?? '') ?>"></label>
                    <label>名称<input name="<?= e($name) ?>[label]" maxlength="40" value="<?= e($definition['label'] ?? '') ?>"></label>
                    <label>类型<select name="<?= e($name) ?>[type]">
                        <?php foreach (Commerce::ATTRIBUTE_TYPES as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $value === ($definition['type'] ?? null) ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>长度单位<select name="<?= e($name) ?>[unit]">
                        <?php foreach (['cm', 'mm', 'm'] as $unit): ?>
                            <option value="<?= e($unit) ?>"<?= $unit === ($definition['unit'] ?? null) ? ' selected' : '' ?>><?= e($unit) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>枚举选项<input name="<?= e($name) ?>[options]" maxlength="2400" value="<?= e(implode(', ', $definition['options'] ?? [])) ?>"></label>
                </div>
                <div class="inline">
                    <?php foreach (['required' => '必填', 'search' => '用于检索筛选', 'compare' => '用于对比'] as $flag => $label): ?>
                        <label class="inline"><input type="checkbox" name="<?= e($name . '[' . $flag . ']') ?>" value="1"<?= !empty($definition[$flag]) ? ' checked' : '' ?>><?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endfor; ?>
        <button>预览受影响商品</button></form>
    <?php endif; ?>
</section>
