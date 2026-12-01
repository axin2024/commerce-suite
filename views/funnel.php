<?php
$from = $_GET['from'] ?? gmdate('Y-m-d',strtotime('-6 days'));
$until = $_GET['until'] ?? gmdate('Y-m-d');
try {
    if (!is_string($from) || !is_string($until)) { throw new RuleViolation('日期无效。',400); }
    $filters = [];
    foreach (['venue','shop'] as $key) {
        $raw = $_GET[$key] ?? '';
        $filters[$key] = $raw === '' ? null : filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($filters[$key] === false) { throw new RuleViolation('筛选编号无效。',400); }
    }
    $report = $app->venueFunnel($id,$from,$until,$filters['venue'],$filters['shop']);
} catch (RuleViolation $error) {
    http_response_code($error->getCode() ?: 403); ?>
    <p class="panel"><?= e($error->getMessage()) ?> <a href="/?page=funnel">返回经营漏斗</a></p>
    <?php return;
}
$venues = $role === 'admin' ? $app->venueCalendar($id) : $app->rows('SELECT DISTINCT v.id,v.title FROM market_venues v
    JOIN venue_visits t ON t.venue_id=v.id JOIN venue_visit_shops s ON s.visit_id=t.id WHERE s.shop_id=? ORDER BY v.id DESC',
    [$user['shop_id']]);
$totals = $report['totals'];
?>
<div class="heading"><h1>会场经营漏斗</h1><a href="/?page=<?= $role === 'admin' ? 'platform' : 'merchant' ?>">返回工作台</a></div>
<form method="get" class="panel">
    <?= field('page','funnel') ?>
    <div class="inputs">
        <label>访问开始日（UTC）<input type="date" required name="from" value="<?= e($from) ?>"></label>
        <label>访问结束日（UTC）<input type="date" required name="until" value="<?= e($until) ?>"></label>
        <label>会场<select name="venue"><option value="">全部会场</option>
            <?php foreach ($venues as $v): ?><option value="<?= e($v['id']) ?>" <?= $filters['venue'] == $v['id'] ? 'selected' : '' ?>><?= e($v['title']) ?> #<?= e($v['id']) ?></option><?php endforeach; ?>
        </select></label>
        <?php if ($role === 'admin'): ?><label>店铺<select name="shop"><option value="">全部店铺</option>
            <?php foreach ($app->rows('SELECT id,name FROM shops ORDER BY name,id') as $s): ?>
                <option value="<?= e($s['id']) ?>" <?= $filters['shop'] == $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
            <?php endforeach; ?></select></label><?php endif; ?>
    </div><button>查看报表</button>
</form>
<section class="panel"><h2>访客与成交</h2>
    <p>按访问日统计。登录买家按账号去重，匿名访客按浏览器会话去重。付款归给此前 7 天内最后一次有效会场点击，按参展店铺的子单拆分。</p>
    <?php if (!$totals['visitors']): ?><p>此范围暂无会场访客。</p><?php endif; ?>
    <dl><?php foreach (['visitors'=>'去重访客','carts'=>'加购人数','buyers'=>'支付人数','orders'=>'成交订单数','conversion'=>'支付转化率'] as $key=>$label): ?>
        <div class="record"><dt><?= e($label) ?></dt><dd><?= e((string)$totals[$key]) ?><?= $key === 'conversion' ? '%' : '' ?></dd></div>
    <?php endforeach; ?></dl>
</section>
<section class="panel"><h2>成交与售后对账</h2>
    <dl><?php foreach (['paid'=>'成交金额','refunds'=>'已退金额','exchanges'=>'换货差价','net'=>'售后净额'] as $key=>$label): ?>
        <div class="record"><dt><?= e($label) ?></dt><dd><?= cash($totals[$key]) ?></dd></div>
    <?php endforeach; ?></dl>
    <h3>最近成交子单</h3>
    <?php if (!$report['details']): ?><p>还没有可归因的成交。</p><?php endif; ?>
    <?php foreach ($report['details'] as $row): ?>
        <article><h4>订单 #<?= e($row['order_id']) ?> · 子单 #<?= e($row['merchant_order_id']) ?></h4>
            <p><?= e($row['title']) ?> #<?= e($row['venue_id']) ?> · <?= e($row['shop']) ?></p>
            <p>点击 <?= e($row['clicked_at']) ?> UTC · 付款 <?= e($row['attributed_at']) ?> UTC</p>
            <p>成交 <?= cash($row['total']) ?> · 退款 <?= cash($row['refunds']) ?> · 换货差价 <?= cash($row['exchanges']) ?></p>
        </article>
    <?php endforeach; ?>
</section>
