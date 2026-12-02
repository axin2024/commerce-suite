<?php
$item = filter_var($_GET['item'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$line = $item ? $app->buyerReviewLine($id, $item) : null;
$review = $line['review'] ?? null;
$states = ['pending' => '待审核', 'public' => '公开', 'hidden' => '已隐藏'];
$outcomes = ['upheld' => '维持原决定', 'restored' => '恢复公开', 'superseded' => '已有更新的决定'];
?>
<section class="panel">
    <h1><?= $review ? '我的已购评价' : '评价已购商品' ?></h1>
    <p><a href="/?page=orders">返回我的订单</a> · <a href="/?page=review_notices">评价处置与申诉通知</a></p>
    <?php if (!$line): ?>
        <p>订单商品不存在或不可查看。</p>
    <?php else: ?>
        <h2><?= e($line['name']) ?></h2>
        <p class="muted"><?= e(implode(' · ', array_filter([$line['color'], $line['size'], $line['sku']], 'strlen'))) ?>
            · 已收 <?= e($line['received']) ?> / <?= e($line['quantity']) ?> 件</p>
        <?php if ($review): ?>
            <p><strong><?= e($review['rating']) ?> 星 · <?= e($states[$review['state']]) ?></strong> · <?= e($review['created_at']) ?> UTC</p>
            <p class="review-content"><?= e($review['body']) ?></p>
            <?php if ($review['images']): ?>
                <ul class="review-photos">
                    <?php foreach ($review['images'] as $photo): ?>
                        <li><img src="/?page=review_image&amp;preview=1&amp;image=<?= e($photo['id']) ?>"
                                alt="晒单图片 <?= e($photo['position']) ?>" loading="lazy">
                            <span><?= e($states[$photo['state']]) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php elseif ((int) $line['received'] !== (int) $line['quantity']): ?>
            <p>这个订单行全部收货或门店核销后即可评价。</p>
        <?php else: ?>
            <?php form('product_review', upload: true); echo field('item', $item); ?>
            <label>评分
                <select name="rating" required>
                    <option value="">请选择</option>
                    <?php for ($stars = 5; $stars >= 1; $stars--): ?><option value="<?= e($stars) ?>"><?= e($stars) ?> 星</option><?php endfor; ?>
                </select>
            </label>
            <label>评价内容<textarea name="body" maxlength="1200" required></textarea></label>
            <p class="muted">每个订单行可提交一次评价。评价会匿名公开，请勿填写联系方式、地址或上传快递面单。</p>
            <label>晒单图片（选填，每张 2 MiB 以内，最多三张）
                <input type="file" name="review_images[]" accept="image/jpeg,image/png,image/webp" multiple></label>
            <label class="review-checkbox"><input type="checkbox" name="share_photos" value="1">同意公开通过审核的晒单图片</label>
            <button>提交评价</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php if (!empty($review['decisions'])): ?>
    <section class="panel">
        <h2>处置与申诉记录</h2>
        <?php foreach ($review['decisions'] as $decision): ?>
            <article class="review-entry" id="decision-<?= e($decision['id']) ?>">
                <p><strong><?= $decision['image_id'] === null ? '评价' : '图片 #' . e($decision['image_id']) ?> · <?= e($states[$decision['new_state']]) ?></strong>
                    · <?= e($decision['created_at']) ?> UTC</p>
                <p class="review-content"><?= e($decision['reason']) ?></p>
                <?php if ($decision['appeal_body'] !== null): ?>
                    <p class="review-content">申诉内容 <?= e($decision['appeal_body']) ?></p>
                    <p><?= e($outcomes[$decision['resolution']] ?? '申诉处理中') ?></p>
                    <?php if ($decision['response'] !== null): ?><p class="review-content"><?= e($decision['response']) ?></p><?php endif; ?>
                <?php elseif ($decision['new_state'] === 'hidden'): ?>
                    <details><summary>申诉这项决定</summary>
                        <?php form('review_appeal'); echo field('item', $item), field('decision', $decision['id']); ?>
                        <label>申诉说明<textarea name="reason" maxlength="400" required></textarea></label>
                        <button class="secondary">提交申诉</button></form>
                    </details>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
