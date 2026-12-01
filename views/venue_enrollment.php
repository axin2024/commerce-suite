<?php $events = $app->openVenueCalendar((int)$user['id']); ?>
<section class="panel" id="venue-enrollment"><details><summary>会场报名与名额</summary>
<?php if ($events): form('venue_apply'); ?>
    <label>会场版本<select name="venue"><?php foreach ($events as $event): ?>
        <option value="<?= e($event['id']) ?>"><?= e($event['title']) ?> #<?= e($event['id']) ?></option><?php endforeach; ?></select></label>
    <label>本店商品<select name="product"><?php foreach ($app->catalog(filters: ['shop'=>$shop['id']]) as $option): ?>
        <option value="<?= e($option['id']) ?>"><?= e($option['sku']) ?> · <?= e($option['name']) ?></option><?php endforeach; ?></select></label>
    <label>活动单价（元）<input name="price" inputmode="decimal" required></label>
    <label>活动件数<input type="number" name="quota" min="1" max="1000000" required></label>
    <button>提交报名</button></form>
<?php else: ?><p>暂无开放排期。</p><?php endif; ?>
<?php foreach ($app->rows('SELECT v.title,p.sku,o.state,o.price,o.quota,o.used FROM venue_offers o
    JOIN market_venues v ON v.id=o.venue_id JOIN products p ON p.id=o.product_id WHERE p.shop_id=? ORDER BY o.id DESC LIMIT 100', [$shop['id']]) as $entry): ?>
    <p><?= e($entry['title']) ?> · <?= e($entry['sku']) ?> · <?= cash($entry['price']) ?>
        · <?= e(['approved'=>'已批准','pending'=>'待审','rejected'=>'已拒绝'][$entry['state']]) ?> · 已占用 <?= e($entry['used']) ?>/<?= e($entry['quota']) ?></p>
<?php endforeach; ?></details></section>
