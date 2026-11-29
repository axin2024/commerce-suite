<?php
$companyId = (int)$account['id'];
$invoiceLines = $app->procurementInvoiceLines($id,$companyId);
$payments = $app->procurementBankBalances($id,$companyId);
$allocations = [];
foreach ($app->procurementBankAllocations($id,$companyId) as $allocation) {
    $allocations[$allocation['bank_id']][] = $allocation;
}
$selectedBank = filter_var($_GET['allocation_bank'] ?? '',FILTER_VALIDATE_INT);
$outstandingLines = array_filter($invoiceLines,static fn($line) => $line['statement_id'] && $line['amount_minor']>$line['applied_minor']);
?>
<?php form('procurement_intake'); echo field('company',$companyId),field('enabled',$account['accepting_requests'] ? 0 : 1); ?>
<button><?= $account['accepting_requests'] ? '停收新询价，继续处理存量单' : '恢复受理新询价' ?></button></form>
<h4>月末关账</h4>
<?php form('procurement_close'); echo field('company',$companyId); ?>
<label>关闭月份 <input name="month" type="month" required></label><button>冻结账单</button></form>
<?php foreach ($app->procurementAging($id,$companyId) as $aging): ?>
<p><a href="#proc-order-<?= e($aging['order_id']) ?>">采购单 #<?= e($aging['order_id']) ?></a> · 已关账余额 <?= cash($aging['outstanding_minor']) ?>
<?php if ($aging['age_days']!==null): ?> · 最早未清收货距今 <?= e($aging['age_days']) ?> 天<?php endif; ?></p>
<?php endforeach; $seenOrders=[]; ?>
<?php if ($invoiceLines): ?>
<div class="procurement-invoice-scroll" role="region" aria-label="应收与账单" tabindex="0">
<table><thead><tr><th>账期</th><th>采购单 / 行</th><th>收货单</th><th>应收项目</th><th>货龄（天）</th><th>金额</th><th>已核销</th><th>账单</th></tr></thead><tbody>
<?php foreach ($invoiceLines as $item): ?>
<tr<?php if (!isset($seenOrders[$item['order_id']])): $seenOrders[$item['order_id']]=true; ?> id="proc-order-<?= e($item['order_id']) ?>"<?php endif; ?>>
<td><?= e(substr($item['period'],0,7)) ?></td><td>#<?= e($item['order_id']) ?> / <?= e($item['line_no']) ?></td>
<td><a href="/?page=procurement&amp;download=receipt&amp;document=<?= e($item['receipt_id']) ?>">#<?= e($item['receipt_id']) ?></a></td>
<td id="proc-receivable-<?= e($item['id']) ?>" tabindex="-1"><?php if ($item['kind']==='return'): ?><a href="/?page=procurement&amp;download=credit&amp;document=<?= e($item['id']) ?>">退货贷项 #<?= e($item['id']) ?></a>
<?php else: ?><?= $item['kind']==='freight' ? '运费' : '货款' ?> #<?= e($item['id']) ?><?php endif; ?></td>
<td><?= e($item['age_days']) ?></td><td><?= cash($item['amount_minor']) ?></td><td><?= cash($item['applied_minor']) ?></td>
<td><?php if ($item['statement_id']): ?><a href="/?page=procurement&amp;download=statement&amp;document=<?= e($item['statement_id']) ?>">下载 #<?= e($item['statement_id']) ?></a>
<?php else: ?>待关账<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<h4>银行到账</h4>
<form method="post" action="/" enctype="multipart/form-data">
<?= field('csrf',$_SESSION['csrf']),field('action','procurement_import'),field('company',$companyId) ?>
<label>流水 CSV（bank_ref,value_date,amount_minor）<input type="file" name="bill" accept=".csv" required></label><button>导入来款</button></form>
<?php foreach ($payments as $payment):
    $bankId = (int)$payment['id'];
    $unapplied = (int)$payment['unapplied_minor'];
?>
<details class="procurement-allocation"<?= $selectedBank===$bankId ? ' open' : '' ?>>
<summary><?= e($payment['value_date']) ?> · <?= e($payment['bank_ref']) ?> · 待核销 <?= cash($unapplied) ?></summary>
<dl class="procurement-allocation-amounts">
<div><dt>已到账</dt><dd><?= cash($payment['amount_minor']) ?></dd></div>
<div><dt>已核销</dt><dd><?= cash((int)$payment['amount_minor']-$unapplied) ?></dd></div>
<div><dt>待核销</dt><dd><?= cash($unapplied) ?></dd></div>
</dl>
<?php if (!empty($allocations[$bankId])): ?>
<ul aria-label="已入账的核销回执">
<?php foreach ($allocations[$bankId] as $entry): ?>
<li>核销 #<?= e($entry['id']) ?> · <?= cash($entry['amount_minor']) ?> ·
<a href="#proc-receivable-<?= e($entry['line_id']) ?>">应收行 #<?= e($entry['line_id']) ?></a> ·
<a href="/?page=procurement&amp;download=statement&amp;document=<?= e($entry['statement_id']) ?>">原账单 #<?= e($entry['statement_id']) ?></a></li>
<?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($unapplied>0 && $outstandingLines): ?>
<form method="post" action="/" data-allocation-balance="<?= e($unapplied) ?>">
<?= field('csrf',$_SESSION['csrf']),field('action','procurement_allocate'),field('allocation_mode','batch'),
    field('bank',$bankId),field('company',$companyId),field('key',bin2hex(random_bytes(16))) ?>
<fieldset><legend>未结应收与本次分配</legend>
<?php foreach ($outstandingLines as $item): $due = (int)$item['amount_minor']-(int)$item['applied_minor']; ?>
<div class="procurement-allocation-line" data-allocation-line>
<label><input type="checkbox" name="lines[]" value="<?= e($item['id']) ?>"> 应收行 #<?= e($item['id']) ?> · 未核销 <?= cash($due) ?></label>
<a href="#proc-receivable-<?= e($item['id']) ?>">采购单 #<?= e($item['order_id']) ?> / 行 <?= e($item['line_no']) ?></a>
<label>分配到应收 #<?= e($item['id']) ?>（分）
<input type="number" name="amounts[<?= e($item['id']) ?>]" min="1" step="1" max="<?= e(min($due,$unapplied)) ?>"></label>
</div>
<?php endforeach; ?>
</fieldset>
<dl class="procurement-allocation-amounts">
<div><dt>本次分配</dt><dd><output data-allocation-total>¥0.00</output></dd></div>
<div><dt>分配后待核销</dt><dd><output data-allocation-left><?= cash($unapplied) ?></output></dd></div>
</dl>
<button>确认分摊</button></form>
<?php elseif ($unapplied>0): ?><p>当前无可分配的已关账应收。余额保留待核销。</p><?php endif; ?>
</details>
<?php endforeach; ?>
