<?php
$companyId = (int)$company['id'];
$branches = array_filter($procurementStores,static fn($store) => (int)$store['company_id']===$companyId);
$change = $_SESSION['procurement_approval_preview'] ?? null;
if (($change['company'] ?? null)!==$companyId) $change = null;
?>
<details class="procurement-scope"<?= $change ? ' open' : '' ?>>
<summary>审批授权 · <?= e($company['billing_name']) ?></summary>
<?php form('procurement_approval_preview'); echo field('company',$companyId); ?>
<label>审批人邮箱 <input type="email" name="email" required maxlength="254" value="<?= e($change['email'] ?? '') ?>"></label>
<fieldset><legend>组织路径</legend>
<ul class="procurement-scope-branches">
<li><label><input type="radio" name="branch" value="all" required<?= $change && $change['selected_store']===null ? ' checked' : '' ?>>
    <?= e($company['billing_name']) ?> #<?= $companyId ?> · 全部已登记门店</label>
    <ul><?php foreach ($branches as $branch): ?>
    <li><label><input type="radio" name="branch" value="<?= e($branch['id']) ?>" required<?= ($change['selected_store'] ?? null)===(int)$branch['id'] ? ' checked' : '' ?>>
    <?= e($branch['name']) ?> · <?= e($branch['store_code']) ?></label></li>
    <?php endforeach; ?></ul>
</li>
<li><label><input type="radio" name="branch" value="0" required<?= ($change['selected_store'] ?? null)===0 ? ' checked' : '' ?>> 清除本法人审批授权</label></li>
</ul>
</fieldset>
<button>预览审批范围</button></form>
<?php if ($change): ?>
<section aria-label="审批范围变更">
<h4><?= empty($change['saved']) ? '确认变更前后' : '已保存的审批范围' ?></h4>
<ul class="procurement-scope-changes">
<?php foreach ($change['stores'] as $branch): ?>
<li><strong><?= e($branch['name']) ?> · <?= e($branch['code']) ?></strong>
<span><?= $branch['before'] ? '此前可审批' : '此前未授权' ?> → <?= $branch['after'] ? '变更后可审批' : '变更后未授权' ?></span></li>
<?php endforeach; ?>
</ul>
<?php if (!$change['stores']): ?><p>该法人尚无已登记门店。</p><?php endif; ?>
<?php if (empty($change['saved'])): form('procurement_approval_scope'); echo field('revision',$change['revision']); ?>
<button>保存审批范围</button></form><?php endif; ?>
</section>
<?php endif; ?>
</details>
