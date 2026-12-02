<?php require_once __DIR__ . '/catalog_media.php'; ?>
<?php if ($comparison): ?>
    <div class="table-wrap catalog-review-table" tabindex="0" role="region" aria-label="版本字段对照">
        <table>
            <caption><?= $canReview ? '发布版本对照' : '草稿与当前商品对照' ?></caption>
            <thead><tr>
                <th scope="col">字段</th>
                <th scope="col">上次发布<?= $comparison['base'] ? ' #' . e($comparison['base']) : '' ?></th>
                <th scope="col"><?= $canReview ? '本次提交' : '当前草稿' ?></th>
                <?php if ($canReview): ?><th scope="col">字段审核意见</th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($comparison['after'] + $comparison['before'] as $key => $row):
                $before = $comparison['before'][$key] ?? [];
                $after = $comparison['after'][$key] ?? [];
                $changed = ($before['value'] ?? null) !== ($after['value'] ?? null);
                ?>
                <tr<?= $changed ? ' class="catalog-review-changed"' : '' ?>>
                    <th scope="row"><?= e($row['label']) ?><?php if ($changed): ?><small> · 有变化</small><?php endif; ?></th>
                    <?php foreach ([$before, $after] as $cell): ?>
                        <td>
                            <?php if (isset($cell['media']) && $cell['media']['withdrawn_at'] === null): $asset = $cell['media']; ?>
                                <img class="storefront-review-thumbnail" src="<?= e(storefrontMediaUrl((int) $asset['id'], true)) ?>"
                                    alt="<?= e($asset['alt']) ?>" width="90" height="70" loading="lazy">
                            <?php elseif (isset($cell['media'])): ?><span class="muted">图片已撤回</span><br><?php endif; ?>
                            <?= nl2br(e(($cell['value'] ?? '') === '' || !isset($cell['value']) ? '—' : $cell['value'])) ?>
                        </td>
                    <?php endforeach; ?>
                    <?php if ($canReview): ?>
                        <td><input name="review_fields[<?= e($key) ?>]" maxlength="250" aria-label="<?= e($row['label']) ?>审核意见"></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($comparison['template']): $reviewTemplate = $comparison['template']; ?>
        <p>当前类目要求 · 模板 v<?= e($reviewTemplate['version']) ?></p>
        <ul>
            <?php foreach ($reviewTemplate['fields'] as $requirement): ?>
                <li><?= e($requirement['label']) ?> · <?= $requirement['required'] ? '必填' : '选填' ?>
                    <?php if ($requirement['type'] === 'composition'): ?> · 各成分比例合计 100%<?php endif; ?>
                    <?php if ($requirement['unit'] !== ''): ?> · 单位 <?= e($requirement['unit']) ?><?php endif; ?>
                    <?php if (!empty($requirement['options'])): ?> · <?= e(implode('、', $requirement['options'])) ?><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php endif; ?>
