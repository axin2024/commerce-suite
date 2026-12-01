<?php
$calendar = $app->venueCalendar($id);
$preview = filter_var($_GET['preview'] ?? null, FILTER_VALIDATE_INT);
$venue = $preview ? $app->previewVenue($id, $preview) : null;
$choices = $app->catalog();
?>
<h1>会场编排与排期</h1>
<section class="panel"><h2>待审商品报名</h2>
<?php $pending = $app->rows("SELECT o.*,v.title,p.sku,s.name AS shop_name FROM venue_offers o JOIN products p ON p.id=o.product_id
    JOIN shops s ON s.id=p.shop_id JOIN market_venues v ON v.id=o.venue_id WHERE o.state='pending' AND v.ends_at>UTC_TIMESTAMP() ORDER BY o.id LIMIT 100"); ?>
<?php if (!$pending): ?><p>暂无待审报名。</p><?php endif; ?>
<?php foreach ($pending as $entry): form('venue_decide'); echo field('offer', $entry['id']); ?>
    <p><?= e($entry['title']) ?> #<?= e($entry['venue_id']) ?> · <?= e($entry['shop_name']) ?> · <?= e($entry['sku']) ?>
        · <?= cash($entry['price']) ?>，限 <?= e($entry['quota']) ?> 件</p>
    <button name="decision" value="approve">批准</button> <button class="secondary" name="decision" value="reject">拒绝</button></form>
<?php endforeach; ?></section>
<?php if ($venue): ?>
    <h2>预览版本 #<?= e($venue['id']) ?></h2>
    <?php require __DIR__ . '/venue_shelves.php'; ?>
    <?php if (!$venue['published_at']): form('venue_publish'); echo field('venue', $venue['id']); ?>
        <p><?= e($venue['starts_at']) ?> 至 <?= e($venue['ends_at']) ?> UTC 对买家可见。重叠排期优先展示最近开始的版本，同一开始时间取最新版本。</p>
        <button>确认发布此排期</button></form>
    <?php endif; ?>
<?php endif; ?>
<section class="panel"><h2>活动日历</h2>
<?php if (!$calendar): ?><p>还没有会场排期。</p><?php endif; ?>
<?php foreach ($calendar as $event): ?>
    <p><a href="/?page=venues&amp;preview=<?= e($event['id']) ?>"><?= e($event['title']) ?> #<?= e($event['id']) ?></a>
        · <?= $event['published_at'] ? '已发布' : '草稿' ?> · <?= e($event['starts_at']) ?> – <?= e($event['ends_at']) ?> UTC</p>
<?php endforeach; ?>
</section>
<section class="panel"><h2>新建会场版本</h2>
<?php form('venue_create'); ?>
<label>会场名称<input required name="title" maxlength="100"></label>
<label>活动介绍<textarea name="intro" maxlength="240"></textarea></label>
<label>排期时区<input required name="timezone" value="Asia/Shanghai"></label>
<label>开始<input required type="datetime-local" name="starts_at"></label>
<label>结束<input required type="datetime-local" name="ends_at"></label>
<label>首图来源商品<select required name="cover_product"><?php foreach ($choices as $item): ?>
    <option value="<?= e($item['id']) ?>"><?= e($item['sku']) ?> · <?= e($item['name']) ?></option>
<?php endforeach; ?></select></label>
<?php for ($i = 0; $i < 5; $i++): ?>
    <fieldset><legend>主题货架 <?= $i + 1 ?></legend>
        <label>选购用途<input name="sections[<?= $i ?>][name]" maxlength="60"></label>
        <label>商品（可多选）<select multiple name="sections[<?= $i ?>][products][]">
            <?php foreach ($choices as $item): ?><option value="<?= e($item['id']) ?>"><?= e($item['sku']) ?> · <?= e($item['name']) ?></option><?php endforeach; ?>
        </select></label>
    </fieldset>
<?php endfor; ?>
<button>保存并预览</button></form></section>
