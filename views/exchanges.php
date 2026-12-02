<?php
$states = ['await_return'=>'待寄回','in_transit'=>'待验收','await_payment'=>'待结算差价','ready'=>'待寄替换件',
    'shipped'=>'替换件已寄出','cancelled'=>'已取消','rejected'=>'验收未通过'];
$checkout = $_SESSION['exchange_checkout'] ?? [];
unset($_SESSION['exchange_checkout']);
?>
<div class="heading"><h1><?= $role === 'buyer' ? '我的换货单' : '换货履约' ?></h1>
    <a href="/?page=<?= $role === 'buyer' ? 'orders' : 'merchant' ?>">返回<?= $role === 'buyer' ? '订单' : '商家工作台' ?></a></div>
<?php if (isset($_GET['item'])):
    $line = $role === 'buyer' ? ($app->rows("SELECT i.*,m.shop_id,m.order_id,
        (SELECT COUNT(*) FROM sale_exchanges x WHERE x.item_id=i.id AND x.state NOT IN ('cancelled','rejected')) AS claimed,
        (SELECT COUNT(*) FROM sale_exchanges x WHERE x.item_id=i.id AND x.state NOT IN ('cancelled','rejected','shipped')) AS in_progress,
        (SELECT COALESCE(SUM(" . Commerce::OPEN_RETURN_QUANTITY . "),0) FROM refunds r WHERE r.item_id=i.id) AS returning
        FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN orders o ON o.id=m.order_id
        WHERE i.id=? AND o.buyer_id=? AND m.status='fulfilled'", [filter_var($_GET['item'],FILTER_VALIDATE_INT) ?: 0,$id])[0] ?? null) : null;
    if (!$line): http_response_code(404); ?><p class="panel">找不到可换货的订单行。</p><?php return; endif;
    $index = (int)$line['quantity'] - (int)$line['claimed'];
    if ($line['in_progress'] || $index <= (int)$line['returning'] + (int)$line['refunded_quantity']): ?>
        <p class="panel">本行正在办理换货或已用完可换数量。</p>
        <a href="/?page=after_sales&amp;item=<?= e($line['id']) ?>">查看该商品已有的售后</a>
    <?php return; endif;
    $credit = Commerce::exchangeUnitCredit($line,$index);
    $choices = array_filter($app->catalog(filters:['shop'=>$line['shop_id'],'available'=>true]), fn($p) => $p['id'] != $line['product_id']);
    ?>
    <section class="panel"><h2>替换 <?= e($line['name']) ?> · <?= e($line['sku']) ?></h2>
    <p>订单 #<?= e($line['order_id']) ?> · 换 1 件 · 原件现金 <?= cash($credit['cash']) ?> · 原件抵扣积分 <?= e($credit['points']) ?></p>
    <?php if (!$choices): ?><p>本店暂时没有可用的替换规格。</p><?php endif; ?>
    <?php foreach ($choices as $choice):
        $delta = max(0,(int)$choice['price']-$credit['points'])-$credit['cash'];
        form('exchange_request', true); echo field('item',$line['id']),field('replacement',$choice['id']),
            field('price',$choice['price']),field('key',bin2hex(random_bytes(16))); ?>
        <p><strong><?= e($choice['name']) ?></strong> · <?= e($choice['sku']) ?> <?= e($choice['color']) ?> <?= e($choice['size']) ?>
            · 售价 <?= cash($choice['price']) ?> · <?= $delta === 0 ? '无现金差价' : ($delta > 0 ? '需补 ' : '应退 ') . cash(abs($delta)) ?></p>
        <label>换货原因<input name="reason" maxlength="80" required></label>
        <?php require __DIR__ . '/after_sales_upload.php'; ?>
        <button>预占此规格并申请换货</button></form>
    <?php endforeach; ?></section>
<?php return; endif;
$where = $role === 'buyer' ? 'x.buyer_id=?' : 'x.shop_id=?';
$params = [$role === 'buyer' ? $id : $user['shop_id']];
if (isset($_GET['exchange'])) {
    $where .= ' AND x.id=?';
    $params[] = filter_var($_GET['exchange'],FILTER_VALIDATE_INT) ?: 0;
}
$rows = $app->rows("SELECT x.*,i.name,i.sku,m.order_id,m.id AS suborder,s.name AS shop_name,
    r.name AS replacement_name,r.color,r.size,p.sku AS replacement_sku FROM sale_exchanges x
    JOIN order_items i ON i.id=x.item_id JOIN merchant_orders m ON m.id=i.merchant_order_id
    JOIN products p ON p.id=x.replacement_id JOIN product_releases r ON r.id=x.release_id
    JOIN shops s ON s.id=x.shop_id WHERE $where ORDER BY x.id DESC LIMIT 100", $params);
if (!$rows):
    if (isset($_GET['exchange'])) { http_response_code(404); } ?>
    <p class="panel"><?= isset($_GET['exchange']) ? '找不到这张换货单。' : '暂无换货单。' ?></p>
<?php endif;
foreach ($rows as $row):
    $difference = (int)$row['cash_delta'];
    $state = $row['state'];
    $startForm = static function(string $action) use ($row): void { form($action); echo field('exchange',$row['id']); }; ?>
    <article class="panel"><div class="heading"><h2><a href="/?page=exchanges&amp;exchange=<?= e($row['id']) ?>">换货 #<?= e($row['id']) ?></a></h2>
        <strong><?= e($states[$state]) ?></strong></div>
    <p><?= e($row['shop_name']) ?> · 订单 #<?= e($row['order_id']) ?> · 子单 #<?= e($row['suborder']) ?></p>
    <p><?= e($row['name']) ?> <?= e($row['sku']) ?> → <?= e($row['replacement_name']) ?> <?= e($row['replacement_sku']) ?>
        <?= e($row['color']) ?> <?= e($row['size']) ?></p>
    <p>原件抵价 <?= cash($row['original_credit']) ?> · 替换价 <?= cash($row['replacement_price']) ?> ·
        <?= $difference === 0 ? '无现金差价' : ($difference > 0 ? '补收 ' : '退还 ') . cash(abs($difference)) ?></p>
    <p>寄回地址 <?= e($row['return_address']) ?></p>
    <?php if ($row['reason']): ?><p>换货原因 <?= e($row['reason']) ?></p><?php endif; ?>
    <?php if ($role === 'buyer' || Commerce::canManage($user, 'support') || Commerce::canManage($user, 'fulfillment')):
        $evidence = $app->rows('SELECT id,position FROM after_sales_evidence WHERE exchange_id=? ORDER BY position', [$row['id']]);
        require __DIR__ . '/after_sales_evidence.php'; ?>
    <?php endif; ?>
    <?php foreach (['return_tracking'=>'寄回运单','inspection'=>'验收说明','ship_tracking'=>'替换件运单','receipt_reference'=>'差价流水'] as $key=>$label):
        if ($row[$key]): ?><p><?= e($label) ?> · <?= e($row[$key]) ?></p><?php endif; endforeach; ?>
    <?php if ($role === 'buyer' && $state === 'await_return'):
        $startForm('exchange_return'); ?><label>寄回承运商及运单号<input name="tracking" required maxlength="100"></label><button>登记寄回</button></form>
        <?php $startForm('exchange_cancel'); ?><button class="secondary">取消换货</button></form>
    <?php elseif ($role === 'merchant' && $state === 'in_transit'):
        $startForm('exchange_inspect'); ?><label>验收说明<input name="note" maxlength="250"></label>
        <button name="decision" value="accept">验收合格</button><button name="decision" value="reject">拒收并释放替换件</button></form>
    <?php elseif ($role === 'buyer' && $state === 'await_payment' && $row['provider'] === 'sandbox'): ?>
        <p>沙箱差价意图 <code><?= e($row['token']) ?></code> · 原支付流水 <?= e($row['payment_reference']) ?></p>
        <a href="/?page=exchanges&amp;exchange=<?= e($row['id']) ?>">刷新沙箱回执状态</a>
    <?php elseif ($role === 'buyer' && $state === 'await_payment'):
        $startForm('exchange_pay');
        if (demoEnabled() && $row['provider'] === 'demo') { echo field('demo','1'); } ?>
        <button><?= $difference > 0 ? '办理补款' : '办理退差' ?></button></form>
        <?php if (($checkout['id'] ?? null) === (int)$row['id']): ?><a href="<?= e($checkout['url']) ?>">前往原支付渠道</a><?php endif;
        $startForm('exchange_lookup'); ?><button class="secondary">查询原渠道回执</button></form>
    <?php elseif ($role === 'merchant' && $state === 'ready'):
        $startForm('exchange_ship'); ?><label>替换件承运商及运单号<input name="tracking" maxlength="100" required></label><button>登记发货</button></form>
    <?php endif; ?></article>
<?php endforeach; ?>
