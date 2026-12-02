<?php
$reviewId = (int) (filter_var($_GET['review'] ?? null, FILTER_VALIDATE_INT) ?: 0);
$before = max(0, (int) (filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT) ?: 0));
$all = ($_GET['queue'] ?? '') === 'all';
$queue = $app->reviewModerationQueue($id, $before, $all);
$hasMore = count($queue) > 20;
if ($hasMore) {
    array_pop($queue);
}
$case = $reviewId > 0 ? $app->reviewModerationCase($id, $reviewId) : null;
$states = ['pending' => '待审核', 'public' => '公开', 'hidden' => '已隐藏'];
$outcomes = ['upheld' => '维持原决定', 'restored' => '恢复公开', 'superseded' => '已有更新的决定'];
$queueQuery = ['page' => 'review_moderation', 'queue' => $all ? 'all' : 'open'];
?>
<section class="panel">
    <h1>评价治理</h1>
    <nav class="category-nav" aria-label="处置队列">
        <a href="/?page=review_moderation"<?= !$all ? ' aria-current="page"' : '' ?>>待处理</a>
        <a href="/?page=review_moderation&amp;queue=all"<?= $all ? ' aria-current="page"' : '' ?>>全部评价</a>
    </nav>
    <form method="get" action="/#moderation-case">
        <?= field('page', 'review_moderation') ?>
        <label>评价编号<input type="number" name="review" min="1" required<?= $reviewId > 0 ? ' value="' . e($reviewId) . '"' : '' ?>></label>
        <button class="secondary">查案件</button>
    </form>
    <?php if (!$queue): ?><p class="muted">当前队列为空。</p><?php endif; ?>
    <?php foreach ($queue as $entry): ?>
        <p><a href="/?<?= e(http_build_query($queueQuery + ['review' => $entry['id']])) ?>#moderation-case">
            #<?= e($entry['id']) ?> · <?= e($entry['name']) ?> · <?= e($entry['shop']) ?></a>
            · <?= e($states[$entry['state']]) ?>
            <?= $entry['pending_images'] ? ' · 图片待审核' : '' ?><?= $entry['open_reports'] ? ' · 举报待处理' : '' ?>
            <?= $entry['open_appeals'] ? ' · 申诉待处理' : '' ?></p>
    <?php endforeach; ?>
    <?php if ($before > 0 || $hasMore): ?>
        <nav class="category-nav" aria-label="评价案件分页">
            <?php if ($before > 0): ?><a href="/?<?= e(http_build_query($queueQuery)) ?>">回到第一页</a><?php endif; ?>
            <?php if ($hasMore): ?><a rel="next" href="/?<?= e(http_build_query($queueQuery + ['before' => $queue[array_key_last($queue)]['id']])) ?>">更早案件</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?php if ($reviewId > 0): ?>
    <section class="panel" id="moderation-case">
        <?php if (!$case): ?><h2>评价不存在</h2><?php else:
            $openTargets = [];
            foreach ($case['reports'] as $report) {
                if ($report['decision_id'] === null) {
                    $openTargets[] = (int) ($report['image_id'] ?? 0);
                }
            }
            ?>
            <h2>评价 #<?= e($case['id']) ?> · <?= e($case['name']) ?></h2>
            <p class="muted"><?= e($case['shop']) ?> · <?= e($case['rating']) ?> 星 · 版本 <?= e($case['content_version']) ?></p>
            <article class="review-entry">
                <h3>评价正文 · <?= e($states[$case['state']]) ?></h3>
                <p class="review-content"><?= e($case['body']) ?></p>
                <?php $photo = null; require __DIR__ . '/review_moderation_form.php'; ?>
            </article>
            <?php foreach ($case['images'] as $photo): ?>
                <article class="review-entry" id="moderate-image-<?= e($photo['id']) ?>">
                    <h3>图片 #<?= e($photo['id']) ?> · <?= e($states[$photo['state']]) ?></h3>
                    <?php $photoUrl = '/?page=review_image&preview=1&image=' . $photo['id']; ?>
                    <a class="review-image-preview" href="<?= e($photoUrl) ?>"><img src="<?= e($photoUrl) ?>" alt="审核图片 <?= e($photo['position']) ?>" loading="lazy"></a>
                    <?php require __DIR__ . '/review_moderation_form.php'; ?>
                </article>
            <?php endforeach; ?>
            <h3>举报记录</h3>
            <?php if (!$case['reports']): ?><p class="muted">暂无举报。</p><?php endif; ?>
            <?php foreach ($case['reports'] as $report): ?>
                <article class="review-entry">
                    <p><strong>#<?= e($report['id']) ?> · <?= $report['image_id'] === null ? '评价正文' : '图片 #' . e($report['image_id']) ?></strong>
                        · 版本 <?= e($report['content_version']) ?>
                        · <?= $report['decision_id'] === null ? '待处理' : '已结案 · 决定 #' . e($report['decision_id']) ?></p>
                    <p class="review-content"><?= e($report['reason']) ?></p>
                    <p class="muted">举报人 #<?= e($report['reporter_id']) ?> · <?= e($report['created_at']) ?> UTC</p>
                </article>
            <?php endforeach; ?>
            <h3>处置与申诉记录</h3>
            <?php if (!$case['decisions']): ?><p class="muted">暂无处置。</p><?php endif; ?>
            <?php foreach ($case['decisions'] as $decision): ?>
                <article class="review-entry" id="decision-<?= e($decision['id']) ?>">
                    <p><strong>决定 #<?= e($decision['id']) ?> · <?= $decision['image_id'] === null ? '评价正文' : '图片 #' . e($decision['image_id']) ?>
                        · <?= e($states[$decision['old_state']]) ?> → <?= e($states[$decision['new_state']]) ?></strong></p>
                    <p class="muted">审核人 #<?= e($decision['reviewer_id']) ?> · 版本 <?= e($decision['content_version']) ?> · <?= e($decision['created_at']) ?> UTC</p>
                    <p class="review-content"><?= e($decision['reason']) ?></p>
                    <?php if ($decision['appeal_body'] !== null): ?>
                        <p class="review-content">申诉说明 <?= e($decision['appeal_body']) ?></p>
                        <?php if ($decision['resolution'] === null):
                            form('review_appeal_decide');
                            echo field('review', $case['id']), field('version', $case['content_version']), field('decision', $decision['id']); ?>
                            <label>申诉结果
                                <select name="resolution" required>
                                    <option value="">请选择</option><option value="upheld">维持原决定</option><option value="restored">恢复公开</option>
                                </select>
                            </label>
                            <label>答复作者<textarea name="reason" maxlength="400" required></textarea></label>
                            <button class="secondary">提交申诉结果</button></form>
                        <?php else: ?>
                            <p>申诉结果 <?= e($outcomes[$decision['resolution']]) ?> · 审核人 #<?= e($decision['resolved_by']) ?>
                                · <?= e($decision['resolved_at']) ?> UTC</p>
                            <p class="review-content"><?= e($decision['response']) ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
