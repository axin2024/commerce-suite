<?php
$categories = $app->categories();
$categoryNames = array_column($categories, 'name', 'id');
$attributeTemplates = $app->activeCategoryTemplates();
$attributeRetry = $_SESSION['catalog_attribute_retry'] ?? [];
unset($_SESSION['catalog_attribute_retry']);
$products = $app->merchantCatalog((int) $user['id']);
$warehouses = $app->merchantWarehouses((int) $user['id']);
$balances = [];
foreach ($app->merchantStock((int) $user['id']) as $balance) {
    $balances[$balance['product_id']][$balance['warehouse_id']] = $balance;
}
$productBatches = [];
foreach ($app->merchantPreorders((int) $user['id']) as $batch) {
    $productBatches[$batch['product_id']][] = $batch;
}
$releaseStates = Commerce::CATALOG_RELEASE_STATES;
$selectedVersion = filter_var($_GET['sku_version'] ?? null, FILTER_VALIDATE_INT);
$galleryAssets = $app->merchantStorefrontMedia((int) $user['id']);
$skuForm = static function (?array $product) use ($app, $categories, $galleryAssets, $categoryNames, $attributeTemplates, $attributeRetry): void {
    $retry = ($attributeRetry['product'] ?? null) === ($product['id'] ?? 0) ? $attributeRetry : [];
    $values = $retry['form'] ?? [];
    $current = $product['proposed_price'] ?? $product['price'] ?? null;
    $selectedCategory = $retry['category'] ?? $product['category_id'] ?? null;
    form('sku_submit');
    echo field('product', $product['id'] ?? 0), field('revision', $product['latest_id'] ?? 0);
    if ($product) {
        echo field('sku', $product['sku']), field('stock', 0);
    }
    ?>
    <div class="inputs">
        <?php if (!$product): ?>
            <label>SKU<input name="sku" value="<?= e($values['sku'] ?? '') ?>" required maxlength="64" pattern="[A-Za-z0-9_\-]+"></label>
            <label>主仓初始在库<input type="number" name="stock" value="<?= e($values['stock'] ?? '0') ?>" min="0" max="1000000000" required></label>
        <?php endif; ?>
        <label>名称<input name="name" value="<?= e($values['name'] ?? $product['proposed_name'] ?? $product['name'] ?? '') ?>" required maxlength="160"></label>
        <label>系列<input name="family" value="<?= e($values['family'] ?? $product['family_name'] ?? '') ?>" required maxlength="160"></label>
        <label>分类<select name="category" data-catalog-category required>
            <option value="">请选择</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?= e($category['id']) ?>"<?= $selectedCategory === $category['id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>颜色<input name="color" value="<?= e($values['color'] ?? $product['color'] ?? '') ?>" maxlength="40"></label>
        <label>尺码或规格<input name="size" value="<?= e($values['size'] ?? $product['size'] ?? '') ?>" maxlength="40"></label>
        <label>售价（元）<input name="price" value="<?= e($values['price'] ?? ($current === null ? '' : number_format($current / 100, 2, '.', ''))) ?>" inputmode="decimal" required></label>
        <label>会员价（选填）<input name="member_price" value="<?= e($values['member_price'] ?? (isset($product['member_price']) ? number_format($product['member_price'] / 100, 2, '.', '') : '')) ?>" inputmode="decimal"></label>
    </div>
    <div class="inline">
        <label class="inline"><input type="checkbox" name="delivery" value="1"<?= ($retry ? !empty($values['delivery']) : ($product['delivery'] ?? 1)) ? ' checked' : '' ?>>配送</label>
        <label class="inline"><input type="checkbox" name="pickup" value="1"<?= ($retry ? !empty($values['pickup']) : ($product['pickup'] ?? 1)) ? ' checked' : '' ?>>门店自提</label>
    </div>
    <div data-catalog-attribute-editor>
        <?php if (isset($attributeTemplates[$selectedCategory])):
            $fieldTemplate = $attributeTemplates[$selectedCategory];
            require __DIR__ . '/catalog_attribute_fields.php';
        endif; ?>
    </div>
    <?php if ($galleryAssets):
        $selectedMedia = $retry ? ($values['gallery'] ?? [])
            : (!empty($product['latest_id']) ? array_column($app->releaseMedia((int) $product['latest_id']), 'id') : []); ?>
        <details<?= $selectedMedia ? ' open' : '' ?>><summary>规格图片</summary>
            <p class="muted">顺序从左到右，第一张是商品封面。可在<a href="/?page=storefront_manage#storefront-media">店铺素材</a>上传更多图片。</p>
            <div class="inputs">
                <?php for ($position = 0; $position < 6; $position++): ?>
                    <label>图片 <?= $position + 1 ?><select name="gallery[]"><option value="">空</option>
                        <?php foreach ($galleryAssets as $option): ?>
                            <?php $selected = (string) $option['id'] === (string) ($selectedMedia[$position] ?? ''); ?>
                            <?php if ($selected || $option['withdrawn_at'] === null): ?>
                                <option value="<?= e($option['id']) ?>"<?= $selected ? ' selected' : '' ?>><?= e($option['alt']) ?> · #<?= e($option['id']) ?><?= $option['withdrawn_at'] ? ' · 已撤回' : '' ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select></label>
                <?php endfor; ?>
            </div>
        </details>
    <?php endif; ?>
    <?php
    $detailRows = $values['detail_blocks'] ?? (!empty($product['latest_id']) ? $app->releaseDetailBlocks((int) $product['latest_id']) : []);
    require __DIR__ . '/product_detail_editor.php';
    ?>
    <div class="inline">
        <button>提交发布审核</button>
        <button class="secondary" name="stage" value="draft">保存草稿并预览</button>
    </div></form>
    <?php
};
?>
<section class="panel" id="products">
    <h2>商品与库存</h2>
    <details><summary>仓库管理</summary>
        <?php foreach ($warehouses as $warehouse): ?>
            <div class="record"><strong><?= e($warehouse['name']) ?> · <?= e($warehouse['code']) ?></strong>
                <span class="muted"><?= e($warehouse['address'] ?? '默认仓库') ?></span></div>
        <?php endforeach; ?>
        <?php foreach ($warehouses as $warehouse):
            form('warehouse_address'); echo field('warehouse', $warehouse['id']); ?>
            <label><?= e($warehouse['name']) ?>寄回地址<input name="address" required value="<?= e($warehouse['address']) ?>"></label>
            <button>保存仓库地址</button></form>
        <?php endforeach; ?>
        <?php form('warehouse_create'); ?>
        <div class="inputs">
            <label>编号<input name="code" maxlength="32" pattern="[A-Za-z0-9_\-]+" required></label>
            <label>仓库名称<input name="name" maxlength="100" required></label>
            <label>仓库地址<input name="address" maxlength="250" required></label>
        </div>
        <button class="secondary">新增仓库</button></form>
    </details>
    <details<?= ($attributeRetry['product'] ?? null) === 0 ? ' open' : '' ?>><summary>新增商品</summary>
        <?php if ($categories): $skuForm(null); else: ?><p class="muted">请先由平台添加商品分类。</p><?php endif; ?>
    </details>
    <?php foreach ($products as $product): ?>
        <details class="inventory" id="sku-version-<?= e($product['latest_id'] ?? 0) ?>"<?= ($attributeRetry['product'] ?? null) === $product['id']
            || $selectedVersion === $product['latest_id'] ? ' open' : '' ?>>
            <summary><?= e($product['name']) ?> · <?= e($product['sku']) ?> · <?= cash($product['price']) ?> · <?= e([
                'active' => '在售', 'draft' => '待发布', 'archived' => '已下架',
            ][$product['status']]) ?>
                <span class="muted">在库 <?= e($product['stock']) ?> · 预占 <?= e($product['reserved']) ?> · 可售 <?= e($product['stock'] - $product['reserved']) ?></span>
            </summary>
            <?php if ($product['latest_id']): ?>
                <p class="muted">最新版本 #<?= e($product['latest_id']) ?> · <?= e($releaseStates[$product['review_state']]) ?>
                    <?php if ($product['release_id']): ?> · 已发布版本 #<?= e($product['release_id']) ?><?php endif; ?>
                    <?php if ($product['draft_origin_id']): ?> · 回滚来源 #<?= e($product['draft_origin_id']) ?><?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($product['pending_release']):
                form('sku_withdraw_review'); echo field('product', $product['id']), field('release', $product['pending_release']); ?>
                <p>待审版本 #<?= e($product['pending_release']) ?> <button class="secondary">撤回待审版本</button></p>
                </form>
            <?php endif; ?>
            <?php if (in_array($product['decision_state'], ['rejected', 'needs_changes'], true)):
                $decision = ['id' => $product['decided_release'], 'state' => $product['decision_state'],
                    'review_reason' => $product['decision_reason'], 'review_fields' => $product['decision_fields']];
                $noteLabels = $app->skuReviewNoteLabels((int) $user['id'], (int) $decision['id']);
                require __DIR__ . '/catalog_review_notes.php';
            endif; ?>
            <?php if ($product['review_state'] === 'draft'):
                $comparison = $app->skuReviewComparison((int) $user['id'], (int) $product['latest_id'], false);
                $canReview = false; ?>
                <details<?= $selectedVersion === $product['latest_id'] ? ' open' : '' ?>>
                    <summary>预览草稿差异</summary>
                    <?php $detailBlocks = $app->releaseDetailBlocks((int) $product['latest_id']); ?>
                    <?php if ($detailBlocks): ?>
                        <section class="panel" aria-label="图文详情预览">
                            <h3>图文详情预览</h3>
                            <?php $previewDetailMedia = true; $enableDetailZoom = false; require __DIR__ . '/product_detail_blocks.php'; ?>
                        </section>
                    <?php endif; ?>
                    <?php require __DIR__ . '/catalog_review_comparison.php'; ?>
                    <?php form('sku_submit_draft'); echo field('product', $product['id']), field('release', $product['latest_id']); ?>
                    <button>提交已保存草稿</button></form>
                </details>
            <?php endif; ?>
            <?php $skuForm($product); ?>
            <?php $history = $app->skuReviewHistory((int) $user['id'], (int) $product['id']);
            $rollbackVersions = array_filter($history, static fn(array $version): bool => $version['id'] !== $product['release_id']
                && $version['category_id'] !== null && in_array($version['state'], ['approved', 'legacy'], true)); ?>
            <?php if ($history): ?>
                <details><summary>版本记录与回滚</summary>
                    <ul>
                        <?php foreach ($history as $version): ?>
                            <li>#<?= e($version['id']) ?> · <?= e($version['name']) ?> · <?= e($releaseStates[$version['state']]) ?>
                                <?php if ($version['reviewed_at']): ?> · <?= e($version['reviewed_at']) ?> UTC<?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($rollbackVersions):
                        form('sku_rollback'); echo field('product', $product['id']), field('revision', $product['latest_id']); ?>
                        <label>已发布历史版本<select name="origin" required>
                            <option value="">请选择</option>
                            <?php foreach ($rollbackVersions as $version): ?>
                                <option value="<?= e($version['id']) ?>">#<?= e($version['id']) ?> · <?= e($version['name']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <button class="secondary">生成回滚草稿</button></form>
                    <?php endif; ?>
                </details>
            <?php endif; ?>
            <?php foreach ($warehouses as $warehouse):
                $balance = $balances[$product['id']][$warehouse['id']] ?? ['stock' => 0, 'reserved' => 0];
                form('sku_stock');
                echo field('product', $product['id']), field('version', $product['version']), field('warehouse', $warehouse['id']); ?>
                <div class="inline">
                    <label><?= e($warehouse['name']) ?><?php if ($warehouse['pickup_location_name'] !== null): ?> · <?= e($warehouse['pickup_location_name']) ?><?= $warehouse['pickup_enabled'] ? '' : '（暂停自提）' ?><?php endif; ?>
                        · 在库 <?= e($balance['stock']) ?> · 预占 <?= e($balance['reserved']) ?> · 可售 <?= e($balance['stock'] - $balance['reserved']) ?>
                        <input name="stock" type="number" min="<?= e($balance['reserved']) ?>" max="1000000000" value="<?= e($balance['stock']) ?>" required></label>
                    <button class="secondary">调整库存</button>
                </div>
                </form>
            <?php endforeach; ?>
            <?php $batches = $productBatches[$product['id']] ?? [];
            if ($batches || $product['status'] === 'active') {
                require __DIR__ . '/preorder_catalog.php';
            } ?>
            <?php if ($product['status'] === 'active'):
                form('sku_unlist'); echo field('product', $product['id']); ?>
                <button class="secondary">立即下架</button></form>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>
<?php if ($attributeTemplates):
    $product = null;
    $retry = [];
    foreach ($attributeTemplates as $fieldTemplate): ?>
        <template id="catalog-category-fields-<?= e($fieldTemplate['category_id']) ?>">
            <?php require __DIR__ . '/catalog_attribute_fields.php'; ?>
        </template>
    <?php endforeach; ?>
    <script src="/catalog-attributes.js" defer></script>
<?php endif; ?>
<script src="/product-detail-editor.js" defer></script>
<script src="/product-detail-media.js" defer></script>
