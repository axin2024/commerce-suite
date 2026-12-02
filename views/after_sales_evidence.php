<?php if ($evidence): ?>
    <ul aria-label="售后凭证">
        <?php foreach ($evidence as $photo): ?>
            <li><a href="/?page=after_sales_evidence&amp;image=<?= e($photo['id']) ?>">查看凭证 <?= e($photo['position']) ?></a></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
