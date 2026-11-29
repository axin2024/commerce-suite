<?php
$selectedCompany = filter_var($_GET['preview_company'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$selectedProduct = filter_var($_GET['preview_sku'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$beforeRevision = filter_var($_GET['price_before'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: PHP_INT_MAX;
$quantity = is_string($_GET['quantity'] ?? null) ? $_GET['quantity'] : '';
$date = is_string($_GET['date'] ?? null) ? $_GET['date'] : null;
$priceBook = null;
$preview = null;
$priceError = null;
if (isset($_GET['preview_company'],$_GET['preview_sku'])) {
    try {
        if (!$selectedCompany || !$selectedProduct) {
            throw new RuleViolation('请选择签约企业和商品规格。');
        }
        $priceBook = $app->procurementSupplierPriceBook($id,$selectedCompany,$selectedProduct,$beforeRevision);
        if (($_GET['pricing_intent'] ?? null) === 'preview' || ($quantity !== '' && ($_GET['pricing_intent'] ?? null) !== 'book')) {
            $quoteQuantity = filter_var($quantity,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
            if (!$quoteQuantity) {
                throw new RuleViolation('请填写 1 至 1000000 件的试算数量。');
            }
            $preview = $app->procurementSupplierPreview($id,$selectedCompany,$selectedProduct,$quoteQuantity,$date ?? '');
        }
    } catch (RuleViolation $error) {
        $priceError = $error->getMessage();
    }
}
$priceProducts = $supplierCatalog;
if ($priceBook && !in_array($selectedProduct,array_map('intval',array_column($priceProducts,'id')),true)) {
    $priceProducts[] = ['id'=>$selectedProduct]+$priceBook['product'];
}
?>
<section aria-labelledby="supplier-price-lookup"><h3 id="supplier-price-lookup">查询协议价目</h3>
<form method="get" action="/#supplier-price-lookup"><?= field('page','procurement') ?>
<label>查询 SKU 或商品名称 <input name="sku_search" value="<?= e($skuSearch) ?>"></label><button>查找商品</button></form>
<form method="get" action="/#supplier-price-lookup"><?= field('page','procurement'),field('sku_search',$skuSearch) ?>
<label>签约企业 <select name="preview_company" required><?php foreach ($companies as $company): ?>
<option value="<?= e($company['id']) ?>"<?= (int)$company['id']===$selectedCompany ? ' selected' : '' ?>><?= e($company['billing_name']) ?></option>
<?php endforeach; ?></select></label>
<label>商品规格 <select name="preview_sku" required><option value="">选择 SKU</option><?php foreach ($priceProducts as $product): ?>
<option value="<?= e($product['id']) ?>"<?= (int)$product['id']===$selectedProduct ? ' selected' : '' ?>><?= e($product['sku']) ?> · <?= e($product['name']) ?></option>
<?php endforeach; ?></select></label>
<label>试算数量 <input type="number" min="1" max="1000000" name="quantity" value="<?= e($quantity) ?>"></label>
<label>试算日期 <input type="date" name="date" value="<?= e($date ?? $priceBook['date'] ?? gmdate('Y-m-d')) ?>"></label>
<button name="pricing_intent" value="book">查看协议价目</button><button name="pricing_intent" value="preview">试算当前协议</button></form>
<?php if ($priceError): ?><p role="alert"><?= e($priceError) ?></p><?php endif; ?>
<?php if ($preview): ?><section aria-label="试算结果"><h4>试算结果 · <?= e($date) ?> · <?= e($preview['quantity']) ?> 件</h4>
<p>协议版 <?= e($preview['revision']) ?> · <?= e($preview['quantity_min']) ?>–<?= e($preview['quantity_max']) ?> 件 · 单价 <?= cash($preview['price_minor']) ?> · 有效至 <?= e($preview['valid_until']) ?></p>
</section><?php endif; ?>
</section>

<?php if ($priceBook): ?>
<section id="supplier-agreements" aria-labelledby="supplier-agreements-heading" tabindex="-1">
<h3 id="supplier-agreements-heading"><?= e($priceBook['product']['billing_name']) ?> · <?= e($priceBook['product']['sku']) ?> · <?= e($priceBook['product']['name']) ?></h3>
<p>价目状态日期 <?= e($priceBook['date']) ?> · <?= e($priceBook['product']['zone']) ?> · 最新发布 v<?= e($priceBook['latest_revision']) ?></p>
<?php foreach (['active'=>'现行价目','scheduled'=>'待生效价目','history'=>'历史价目'] as $status=>$label): ?>
<section aria-label="<?= e($label) ?>"><h4><?= e($label) ?></h4>
<?php if (!$priceBook['groups'][$status]): ?><p>本页暂无<?= e($label) ?>。</p><?php endif; ?>
<?php foreach ($priceBook['groups'][$status] as $version): ?>
<p><strong>协议 v<?= e($version['revision']) ?></strong> · <?= e($version['valid_from']) ?> 至 <?= e($version['valid_until']) ?>（含截止日）
<?php if ($status==='history'): ?> · <?= $version['expired'] ? '已过期' : '已被替代' ?><?php endif; ?></p>
<div class="table-wrap" role="region" tabindex="0" aria-label="<?= e($label.' v'.$version['revision']) ?>">
<table><thead><tr><th scope="col">数量区间</th><th scope="col">优先级</th><th scope="col">单价</th></tr></thead><tbody>
<?php foreach ($version['tiers'] as $tier): ?><tr><td><?= e($tier['quantity_min']) ?>–<?= e($tier['quantity_max']) ?> 件</td>
<td><?= e($tier['priority']) ?></td><td><?= cash($tier['price_minor']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endforeach; ?></section>
<?php endforeach; ?>
<?php if ($priceBook['next_before']): ?>
<a href="/?<?= e(http_build_query(['page'=>'procurement','sku_search'=>$skuSearch,'preview_company'=>$selectedCompany,'preview_sku'=>$selectedProduct,
    'price_before'=>$priceBook['next_before'],'quantity'=>$quantity,'date'=>$date,'pricing_intent'=>is_string($_GET['pricing_intent'] ?? null) ? $_GET['pricing_intent'] : null])) ?>#supplier-agreements">更早的协议版本</a>
<?php endif; ?></section>

<?php if ($priceBook['product']['status']==='active'): ?>
<section aria-labelledby="supplier-publish-agreement"><h3 id="supplier-publish-agreement">发布协议版本</h3>
<?php form('procurement_pricing'); echo field('company',$selectedCompany),field('product',$selectedProduct),field('sku_search',$skuSearch); ?>
<?= field('revision',$priceBook['latest_revision']) ?>
<p>基于 v<?= e($priceBook['latest_revision']) ?> 发布新版</p>
<label>起始日 <input type="date" name="from" required></label>
<label>截止日 <input type="date" name="until" required></label>
<label>每行填数量下限,上限,优先级,单价（分）<textarea name="tiers" required placeholder="1,99,0,1000&#10;100,1000000,0,900"></textarea></label>
<button>发布协议价</button></form></section>
<?php endif; endif; ?>
