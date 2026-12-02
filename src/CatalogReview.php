<?php

declare(strict_types=1);

trait CatalogReview
{
    public const CATALOG_RELEASE_STATES = [
        'legacy' => '旧版导入', 'draft' => '草稿', 'pending' => '待审核', 'approved' => '已通过',
        'rejected' => '已退回', 'needs_changes' => '待补充材料', 'withdrawn' => '已撤回',
    ];
    private const SKU_REVIEW_FIELDS = [
        'name' => '商品名称', 'category_id' => '商品分类', 'family_id' => '商品系列', 'color' => '颜色',
        'size' => '尺码或规格', 'price' => '售价', 'member_price' => '会员价', 'delivery' => '配送', 'pickup' => '门店自提',
    ];
    private const STOREFRONT_REVIEW_FIELDS = [
        'title' => '店面标题', 'slug' => '短地址', 'description' => '店铺介绍', 'cover_id' => '封面', 'sections' => '店内分组',
    ];

    private function validatedReviewNotes(string $decision, string $reason, array $notes, array $allowed): array
    {
        $reason = trim($reason);
        $fields = [];
        if (!preg_match('/^.{0,250}$/usD', $reason) || count($notes) > 64) {
            throw new RuleViolation('请检查审核意见，每条最多 250 字。');
        }
        foreach ($notes as $key => $note) {
            if (!is_string($note) || !preg_match('/^.{0,250}$/usD', $note)) {
                throw new RuleViolation('审核意见包含无效字段或超过 250 字。');
            }
            if (trim($note) !== '') {
                if (!isset($allowed[$key])) {
                    throw new RuleViolation('该字段不在送审版本中，请刷新后核对。');
                }
                $fields[$key] = trim($note);
            }
        }
        if ($decision !== 'approved' && $reason === '' && !$fields) {
            throw new RuleViolation('请填写审核意见或需要修正的字段。');
        }
        if ($decision === 'approved' && $fields) {
            throw new RuleViolation('字段修正意见适用于退回或请商家补充材料。');
        }
        ksort($fields);
        return [$reason, $fields];
    }

    private function sameReviewDecision(array $proposal, int $admin, string $decision, string $reason, array $fields): bool
    {
        if ($proposal['state'] !== $decision || (int) $proposal['reviewed_by'] !== $admin || $proposal['review_reason'] !== trim($reason)) {
            return false;
        }
        $normalized = [];
        foreach ($fields as $key => $note) {
            if (!is_string($note)) {
                return false;
            }
            if (trim($note) !== '') {
                $normalized[$key] = trim($note);
            }
        }
        $saved = json_decode($proposal['review_fields'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        ksort($saved);
        ksort($normalized);
        return $saved === $normalized;
    }

    private function withdrawPendingSku(int $merchant, int $product, ?int $expected = null): void
    {
        $row = $this->one('SELECT id FROM product_releases WHERE pending_product_id=? FOR UPDATE', [$product]);
        if ($expected !== null && (int) ($row['id'] ?? 0) !== $expected) {
            throw new RuleViolation('待审版本已变化，请刷新商品。');
        }
        if ($row) {
            $this->query("UPDATE product_releases SET state='withdrawn' WHERE id=?", [$row['id']]);
            $this->audit($merchant, 'catalog.release_withdrawn', (int) $row['id'], ['product_id' => $product]);
        }
    }

    public function submitSkuDraft(int $merchant, int $product, int $release): void
    {
        $this->transaction(function () use ($merchant, $product, $release): void {
            $shop = $this->lockMerchantCatalog($merchant);
            $current = $this->one('SELECT release_id FROM products WHERE id=? AND shop_id=? FOR UPDATE', [$product, $shop]);
            if (!$current) {
                throw new RuleViolation('商品不存在。');
            }
            $draft = $this->one('SELECT * FROM product_releases WHERE product_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$product]);
            if ((int) ($draft['id'] ?? 0) !== $release || !in_array($draft['state'], ['draft', 'pending'], true)) {
                throw new RuleViolation('请刷新并提交当前的商品草稿。');
            }
            if ($draft['state'] === 'pending') {
                return;
            }
            $this->checkReleaseAttributes($release, $draft, false);
            $this->withdrawPendingSku($merchant, $product);
            $this->query("UPDATE product_releases SET state='pending',submitted_by=?,submitted_at=UTC_TIMESTAMP(),review_base_id=? WHERE id=?",
                [$merchant, $current['release_id'], $release]);
            $this->audit($merchant, 'catalog.release_submitted', $release,
                ['product_id' => $product, 'based_on' => $current['release_id'], 'rollback_origin' => $draft['draft_origin_id']]);
        });
    }

    public function withdrawSkuReview(int $merchant, int $product, int $release): void
    {
        $this->transaction(function () use ($merchant, $product, $release): void {
            $shop = $this->lockMerchantCatalog($merchant);
            if (!$this->one('SELECT id FROM products WHERE id=? AND shop_id=? FOR UPDATE', [$product, $shop])) {
                throw new RuleViolation('商品不存在。');
            }
            $this->withdrawPendingSku($merchant, $product, $release);
        });
    }

    public function prepareSkuRollback(int $merchant, int $product, int $base, int $origin): int
    {
        $shop = $this->shopActor($merchant, 'catalog')['shop_id'];
        $row = $this->one("SELECT r.*,f.name AS family_name,p.sku FROM product_releases r
            JOIN products p ON p.id=r.product_id JOIN product_families f ON f.id=r.family_id
            WHERE r.id=? AND p.id=? AND p.shop_id=? AND r.category_id IS NOT NULL
            AND r.state IN ('approved','legacy') AND r.id<>p.release_id", [$origin, $product, $shop]);
        if (!$row) {
            throw new RuleViolation('请选择本商品此前已发布的版本。');
        }
        return $this->submitSku($merchant, $product, $row['sku'], $row['name'], (int) $row['price'], 0, (int) $row['category_id'],
            $row['family_name'], $row['color'], $row['size'], (bool) $row['delivery'], (bool) $row['pickup'], $base,
            $row['member_price'] === null ? null : (int) $row['member_price'], draft: true, origin: $origin);
    }

    public function skuReviewHistory(int $merchant, int $product): array
    {
        $shop = $this->shopActor($merchant, 'catalog')['shop_id'];
        return $this->rows('SELECT r.id,r.name,r.state,r.review_reason,r.review_fields,r.reviewed_at,r.category_id,
            r.draft_origin_id FROM product_releases r JOIN products p ON p.id=r.product_id
            WHERE p.id=? AND p.shop_id=? ORDER BY r.id DESC LIMIT 30', [$product, $shop]);
    }

    private function changedCatalogReviewFields(array $before, array $after): array
    {
        return array_keys(array_filter($after + $before, static fn(array $row, string $key): bool =>
            ($before[$key]['value'] ?? null) !== ($after[$key]['value'] ?? null), ARRAY_FILTER_USE_BOTH));
    }

    private function skuReviewValues(array $release, bool $includeRequirements = false): array
    {
        $rows = [];
        foreach (self::SKU_REVIEW_FIELDS as $key => $label) {
            $value = $release[$key];
            $display = match ($key) {
                'price', 'member_price' => $value === null ? '' : '¥' . number_format($value / 100, 2, '.', ''),
                'category_id' => $release['category_name'] ?? (string) $value,
                'family_id' => $release['family_name'] ?? (string) $value,
                'delivery', 'pickup' => $value ? '支持' : '不支持',
                default => (string) $value,
            };
            $rows[$key] = ['key' => $key, 'label' => $label, 'value' => $display];
        }
        $category = $release['category_id'] === null ? null : (int) $release['category_id'];
        $details = $this->catalogAttributeDetails((int) $release['id'], $category, !$includeRequirements);
        foreach ($details['fields'] as $detail) {
            $key = 'attr.' . $detail['key'];
            $rows[$key] = ['key' => $key, 'label' => $detail['label'], 'value' => $detail['value']];
        }
        foreach ($this->releaseMedia((int) $release['id']) as $index => $media) {
            $position = $index + 1;
            $key = 'gallery.' . $position;
            $rows[$key] = ['key' => $key, 'label' => '商品图片 ' . $position,
                'value' => '#' . $media['id'] . ' ' . $media['alt'], 'media' => $media];
        }
        foreach ($this->releaseDetailBlocks((int) $release['id']) as $block) {
            $position = $block['position'];
            $key = 'body.' . $position;
            $text = $block['description'];
            $rows[$key] = ['key' => $key, 'label' => '商品正文第 ' . $position . ' 项', 'value' => $text];
            if ($block['media_id'] !== null) {
                $rows[$key]['media'] = ['id' => $block['media_id'], 'alt' => $block['alt'], 'withdrawn_at' => $block['withdrawn_at']];
                $rows[$key]['value'] = '#' . $block['media_id'] . ' ' . $block['alt'] . ($text === '' ? '' : "\n" . $text);
            }
        }
        return $rows;
    }

    public function skuReviewComparison(int $viewer, int $release, bool $reviewer): array
    {
        if ($reviewer) {
            $this->actor($viewer, 'admin');
        } else {
            $shop = $this->shopActor($viewer, 'catalog')['shop_id'];
        }
        $proposal = $this->skuReviewVersion($release);
        if (!$proposal || ($reviewer ? $proposal['state'] !== 'pending' : $proposal['shop_id'] !== $shop)) {
            return [];
        }
        return $this->compareSkuReviewVersion($proposal, $reviewer ? $proposal['review_base_id'] : $proposal['release_id']);
    }

    private function skuReviewVersion(int $release): ?array
    {
        return $this->one('SELECT r.*,p.release_id,p.shop_id,c.name AS category_name,f.name AS family_name FROM product_releases r
            JOIN products p ON p.id=r.product_id LEFT JOIN product_categories c ON c.id=r.category_id
            LEFT JOIN product_families f ON f.id=r.family_id WHERE r.id=?', [$release]);
    }

    private function compareSkuReviewVersion(array $proposal, ?int $base): array
    {
        $published = $base === null ? null : $this->skuReviewVersion($base);
        $category = (int) $proposal['category_id'];
        $template = $category ? ($this->activeCategoryTemplates($category)[$category] ?? null) : null;
        return ['base' => $base, 'before' => $published ? $this->skuReviewValues($published) : [],
            'after' => $this->skuReviewValues($proposal, true), 'template' => $template];
    }

    public function skuReviewNoteLabels(int $merchant, int $release): array
    {
        $shop = $this->shopActor($merchant, 'catalog')['shop_id'];
        $proposal = $this->skuReviewVersion($release);
        if (!$proposal || $proposal['shop_id'] !== $shop) {
            return [];
        }
        $comparison = $this->compareSkuReviewVersion($proposal, $proposal['review_base_id']);
        return array_column($comparison['after'] + $comparison['before'], 'label', 'key');
    }
}
