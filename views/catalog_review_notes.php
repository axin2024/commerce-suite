<?php $fieldNotes = json_decode($decision['review_fields'] ?? '[]', true, 512, JSON_THROW_ON_ERROR); ?>
<div class="catalog-review-notes">
    <p>版本 #<?= e($decision['id']) ?> · <?= e(Commerce::CATALOG_RELEASE_STATES[$decision['state']]) ?></p>
    <?php if ($decision['review_reason']): ?><p><?= e($decision['review_reason']) ?></p><?php endif; ?>
    <?php if ($fieldNotes): ?>
        <ul>
            <?php foreach ($fieldNotes as $key => $note): ?>
                <li><strong><?= e($noteLabels[$key] ?? $key) ?></strong> · <?= e($note) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
