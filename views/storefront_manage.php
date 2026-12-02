<?php
require_once __DIR__ . '/catalog_media.php';
$actor = (int) $user['id'];
$records = $app->merchantStorefront($actor);
$draft = $records['draft'];
$live = $records['live'];
$assets = $app->merchantStorefrontMedia($actor);
$assetsById = array_column($assets, null, 'id');
$products = $app->merchantCatalog($actor);
$sections = $draft ? json_decode($draft['sections'], true, 512, JSON_THROW_ON_ERROR) : [];
$labels = Commerce::CATALOG_RELEASE_STATES;
?>
<div class="heading"><h1>店面管理</h1><a href="/?page=merchant">返回商家中心</a></div>
<?php if ($live): ?><p>在售店面 <a href="<?= e(storefrontUrl($live['slug'])) ?>">/s/<?= e($live['slug']) ?></a> · 版本 #<?= e($live['revision_id']) ?></p><?php endif; ?>
<?php if ($draft && ($_GET['preview'] ?? '') === '1'):
    $storefront = $draft;
    $storefront['cover_alt'] = $assetsById[$draft['cover_id']]['alt'] ?? '';
    $storefront['cover_withdrawn_at'] = $assetsById[$draft['cover_id']]['withdrawn_at'] ?? null;
    $preview = true; ?>
    <p role="status">店面预览 · 版本 #<?= e($draft['id']) ?> · <?= e($labels[$draft['state']]) ?></p>
    <?php require __DIR__ . '/storefront_brand.php'; ?>
    <p><a href="/?page=storefront_manage">返回编辑</a></p>
<?php else: ?>
    <section class="panel" id="storefront-editor" aria-labelledby="storefront-editor-title">
        <h2 id="storefront-editor-title">店面内容</h2>
        <?php if ($draft): ?>
            <p>当前版本 #<?= e($draft['id']) ?> · <?= e($labels[$draft['state']]) ?></p>
            <?php if ($records['pending']):
                form('storefront_withdraw'); echo field('revision', $records['pending']['id']); ?>
                <p>待审版本 #<?= e($records['pending']['id']) ?> <button class="secondary">撤回待审版本</button></p></form>
            <?php endif; ?>
            <?php if (in_array($records['review']['state'] ?? '', ['rejected', 'needs_changes'], true)):
                $decision = $records['review'];
                $noteLabels = Commerce::storefrontReviewNoteLabels();
                require __DIR__ . '/catalog_review_notes.php';
            endif; ?>
            <div class="inline">
                <a href="/?page=storefront_manage&amp;preview=1">预览该版本</a>
                <?php if ($draft['state'] === 'draft'): form('storefront_submit'); echo field('revision', $draft['id']); ?>
                    <button>提交版本审核</button></form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php form('storefront_save'); echo field('revision', $draft['id'] ?? 0); ?>
        <div class="inputs">
            <label>店面标题<input name="title" value="<?= e($draft['title'] ?? '') ?>" maxlength="100" required></label>
            <label>店面短地址<input name="slug" value="<?= e($draft['slug'] ?? '') ?>" minlength="3" maxlength="48" pattern="[a-z0-9][a-z0-9\-]{1,46}[a-z0-9]" placeholder="north-market" required></label>
            <label>封面图片<select name="cover_id"><option value="">暂不设置封面</option>
                <?php foreach ($assets as $asset): ?>
                    <?php $selected = $asset['id'] === ($draft['cover_id'] ?? null); ?>
                    <?php if ($selected || $asset['withdrawn_at'] === null): ?>
                        <option value="<?= e($asset['id']) ?>"<?= $selected ? ' selected' : '' ?>><?= e($asset['alt']) ?> · #<?= e($asset['id']) ?><?= $asset['withdrawn_at'] ? ' · 已撤回' : '' ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select></label>
        </div>
        <label>店面介绍<textarea name="description" maxlength="600" rows="3"><?= e($draft['description'] ?? '') ?></textarea></label>
        <?php if ($products): ?>
            <details open><summary>店内分类与推荐位</summary>
                <?php for ($index = 0; $index < 5; $index++): $section = $sections[$index] ?? []; ?>
                    <fieldset class="storefront-group"><legend>分组 <?= $index + 1 ?></legend>
                        <label>分组名<input name="sections[<?= $index ?>][name]" maxlength="40" value="<?= e($section['name'] ?? '') ?>"<?= $index === 0 ? ' placeholder="本周推荐"' : '' ?>></label>
                        <label>分组商品（最多 12 种）
                            <select name="sections[<?= $index ?>][products][]" multiple size="3">
                                <?php foreach ($products as $product): ?>
                                    <option value="<?= e($product['id']) ?>"<?= in_array((int) $product['id'], $section['products'] ?? [], true) ? ' selected' : '' ?>><?= e($product['sku']) ?> · <?= e($product['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </fieldset>
                <?php endfor; ?>
            </details>
        <?php endif; ?>
        <button>保存新草稿</button>
        </form>
    </section>
    <section class="panel" id="storefront-media" aria-labelledby="storefront-media-title">
        <h2 id="storefront-media-title">店铺素材</h2>
        <form method="post" enctype="multipart/form-data">
            <?= field('csrf', $_SESSION['csrf']), field('action', 'storefront_upload') ?>
            <div class="inputs">
                <label>图片（2 MiB 内）<input type="file" name="storefront_photo" accept="image/jpeg,image/png,image/webp" required></label>
                <label>替代文字<input name="alt" maxlength="160" required></label>
            </div>
            <button>上传到素材库</button>
        </form>
        <?php if ($assets): ?>
        <p class="muted">撤回后，使用这张图片的页面将保留替代说明。</p>
        <ul class="storefront-assets">
            <?php foreach ($assets as $asset): ?><li>
                <?php if ($asset['withdrawn_at'] === null): ?>
                    <img src="<?= e(storefrontMediaUrl((int) $asset['id'], true)) ?>" alt="<?= e($asset['alt']) ?>" width="120" height="90" loading="lazy">
                <?php endif; ?>
                <span><?= e($asset['alt']) ?> · #<?= e($asset['id']) ?><?= $asset['withdrawn_at'] ? ' · 已撤回' : '' ?></span>
                <?php if ($asset['withdrawn_at'] === null):
                    form('storefront_withdraw_media'); echo field('media', $asset['id']); ?>
                    <button class="secondary" aria-label="撤回图片 <?= e($asset['alt']) ?>">撤回图片</button></form>
                <?php endif; ?>
            </li><?php endforeach; ?>
        </ul><?php endif; ?>
    </section>
<?php endif; ?>
