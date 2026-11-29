<?php foreach ($app->procurementStoreAwards($id,(int)$store['id'],$orderFilter ?: null) as $award): ?>
<section id="award-<?= e($award['id']) ?>" aria-labelledby="award-title-<?= e($award['id']) ?>"><h4 id="award-title-<?= e($award['id']) ?>">授标 #<?= e($award['id']) ?> · <?= e($award['subject']) ?></h4>
<p><?= e($award['supplier']) ?> · 获选报价 #<?= e($award['bid_id']) ?> · 版本 <?= e($award['bid_revision']) ?></p>
<p>发起门店 #<?= e($award['buyer_org_id']) ?> · 收货门店 <?= e($store['name']) ?> #<?= e($store['id']) ?> ·
结算法人 <?= e($store['billing_name']) ?> #<?= e($award['billing_org_id']) ?></p>
<p><?= e(['pending'=>'待总部审批','approved'=>'已批准','rejected'=>'已驳回','ordered'=>'已下单'][$award['status']]) ?>
· 金额 <?= cash($award['total_minor']) ?> · 成本中心可用预算 <?= cash($award['remaining_minor']) ?>
<?php if ((int)$store['manager_id']===$id): ?> · 法人可用授信 <?= cash($award['credit_available_minor']) ?><?php endif; ?>
<?php if ($award['order_id']): ?> · <a href="/?page=procurement&amp;store=<?= e($store['id']) ?>&amp;order=<?= e($award['order_id']) ?>">采购订单 #<?= e($award['order_id']) ?></a> · <?= e($award['delivery_state']) ?><?php endif; ?></p>
<?php if ($award['decision_reason']): ?><p>审批意见 · <?= e($award['decision_reason']) ?></p><?php endif; ?>
<?php if ($award['decision_id']): ?><p>审批回执 #<?= e($award['decision_id']) ?>
<?php if ($award['decision_remaining_minor'] !== null): ?> · 审批后余额 <?= cash($award['decision_remaining_minor']) ?><?php endif; ?></p>
<ul class="approval-result"><?php foreach ($award['lines'] as $line): ?>
    <li><?= e($line['specification']) ?> · 已批准 <?= e($line['approved_qty']) ?> / <?= e($line['requested_qty']) ?> 件</li>
<?php endforeach; ?></ul><?php endif; ?>
<?php if ($award['status']==='pending' && ((int)$store['manager_id']===$id || $store['approval_delegate'])):
    form('procurement_decision'); echo field('award',$award['id']),field('store',$store['id']); ?>
<p><?= e($award['cost_center']) ?> · <?= e(substr($award['budget_period'],0,7)) ?>预算 · 运费 <?= cash($award['freight_minor']) ?></p>
<?php foreach ($award['lines'] as $line): ?><label><?= e($line['specification']) ?> · 批准数量（填 0 驳回本行）
    <small>申请 <?= e($line['requested_qty']) ?> 件 · 单价 <?= cash($line['price_minor']) ?></small>
    <input required name="qty[<?= e($line['line_no']) ?>]" type="number" min="0" max="<?= e($line['requested_qty']) ?>" value="<?= e($line['requested_qty']) ?>" data-approval-price="<?= e($line['price_minor']) ?>"></label>
<?php endforeach; ?>
<label>核减或驳回理由 <input name="reason" maxlength="200"></label>
<dl class="approval-budget" data-approval-budget data-remaining="<?= e($award['remaining_minor']) ?>" data-request="<?= e($award['total_minor']) ?>" data-freight="<?= e($award['freight_minor']) ?>">
    <div><dt>剩余预算</dt><dd><?= cash($award['remaining_minor']) ?></dd></div>
    <div><dt>申请额（已占用）</dt><dd><?= cash($award['total_minor']) ?></dd></div>
    <div><dt id="approval-balance-<?= e($award['id']) ?>">预计审批后余额</dt><dd><output aria-labelledby="approval-balance-<?= e($award['id']) ?>"><?= cash($award['remaining_minor']) ?></output></dd></div>
</dl>
<button>确认审批</button></form>
<?php endif; ?>
<?php if ($award['order_id'] && ((int)$store['manager_id']===$id || $store['duty']!==null)): ?>
<?php $canReceive = (int)$store['manager_id']===$id || $store['duty']==='receiver'; if ($canReceive):
form('procurement_receive'); echo field('order',$award['order_id']),field('store',$store['id']); ?>
<label>采购行 <select name="line"><?php foreach ($award['lines'] as $line): if (!$line['approved_qty']) continue; ?>
<option value="<?= e($line['line_no']) ?>"><?= e($line['specification']) ?> · 订单数量 <?= e($line['approved_qty']) ?></option>
<?php endforeach; ?></select></label><label>送货单号 <input name="delivery_ref" required maxlength="96"></label>
<label>本批实收 <input name="accepted" type="number" min="0" required></label>
<label>本批破损 <input name="damaged" type="number" min="0" required value="0"></label><button>登记到货</button></form>
<?php endif; foreach ($app->procurementReceipts($id,(int)$award['order_id']) as $r): ?>
<p id="receipt-<?= e($r['id']) ?>">回执 #<?= e($r['id']) ?> · 采购行 <?= e($r['line_no']) ?> · 送货单 <?= e($r['delivery_ref']) ?> · 实收 <?= e($r['accepted_qty']) ?> ·
破损 <?= e($r['damaged_qty']) ?> · 签收后待补 <?= e($r['open_qty']) ?> · 货值 <?= cash($r['amount_minor']) ?></p>
<a href="/?page=procurement&amp;download=receipt&amp;document=<?= e($r['id']) ?>">下载收货单</a>
<?php if ($canReceive && $r['accepted_qty']): form('procurement_return'); echo field('store',$store['id']),field('receipt',$r['id']); ?>
<label>退货单号 <input name="reference" required maxlength="96"></label>
<label>退货数量 <input type="number" name="quantity" min="1" max="<?= e($r['accepted_qty']) ?>" required></label><button>登记退货</button></form>
<?php endif; ?>
<?php endforeach; endif; ?></section><?php endforeach; ?>
