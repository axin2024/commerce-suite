<?php

declare(strict_types=1);

trait StorefrontOperations
{
    public function uploadStorefrontMedia(int $merchant, string $content, string $alt): int
    {
        $alt = trim($alt);
        $shape = $content !== '' && strlen($content) <= 2 * 1024 * 1024 ? @getimagesizefromstring($content) : false;
        if (!$shape || !in_array($shape['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || $shape[0] < 1 || $shape[1] < 1 || $shape[0] > 4096 || $shape[1] > 4096
            || !preg_match('/^.{1,160}$/usD', $alt)) {
            throw new RuleViolation('请上传 2 MiB 内的 JPEG、PNG 或 WebP 图片，最长边不超过 4096 像素，并填写替代文字。');
        }
        return $this->transaction(function () use ($merchant, $content, $alt, $shape): int {
            $shop = $this->lockMerchantCatalog($merchant);
            $id = $this->insert('INSERT INTO storefront_media (shop_id,mime,alt,width,height,content,uploaded_by)
                VALUES (?,?,?,?,?,?,?)', [$shop, $shape['mime'], $alt, $shape[0], $shape[1], $content, $merchant]);
            $this->audit($merchant, 'storefront.media_uploaded', $id, ['shop_id' => $shop]);
            return $id;
        });
    }

    public function merchantStorefrontMedia(int $merchant): array
    {
        $actor = $this->shopActor($merchant, 'catalog');
        return $this->rows('SELECT id,alt,width,height,withdrawn_at FROM storefront_media WHERE shop_id=? ORDER BY id DESC', [$actor['shop_id']]);
    }

    public function storefrontMedia(int $media, int $viewer = 0): ?array
    {
        if ($viewer) {
            $actor = $this->profile($viewer);
            if ($actor['role'] === 'merchant' && self::canManage($actor, 'catalog')) {
                return $this->one('SELECT mime,content FROM storefront_media WHERE id=? AND shop_id=? AND withdrawn_at IS NULL',
                    [$media, $actor['shop_id']]);
            }
            if ($actor['role'] === 'admin') {
                return $this->one("SELECT m.mime,m.content FROM storefront_media m WHERE m.id=? AND m.withdrawn_at IS NULL AND (
                    EXISTS (SELECT 1 FROM storefront_revisions r WHERE r.cover_id=m.id AND r.shop_id=m.shop_id
                        AND (r.state='pending' OR EXISTS (SELECT 1 FROM storefront_revisions p
                            WHERE p.pending_shop_id=r.shop_id AND p.review_base_id=r.id)))
                    OR EXISTS (SELECT 1 FROM product_release_media rm JOIN product_releases r ON r.id=rm.release_id
                        JOIN products p ON p.id=r.product_id WHERE rm.media_id=m.id AND p.shop_id=m.shop_id
                        AND (r.state='pending' OR EXISTS (SELECT 1 FROM product_releases pending
                            WHERE pending.pending_product_id=r.product_id AND pending.review_base_id=r.id)))
                    OR EXISTS (SELECT 1 FROM product_release_details d JOIN product_releases r ON r.id=d.release_id
                        JOIN products p ON p.id=r.product_id WHERE d.media_id=m.id AND p.shop_id=m.shop_id
                        AND (r.state='pending' OR EXISTS (SELECT 1 FROM product_releases pending
                            WHERE pending.pending_product_id=r.product_id AND pending.review_base_id=r.id))))", [$media]);
            }
            return null;
        }
        return $this->one("SELECT m.mime,m.content FROM storefront_media m JOIN shops s ON s.id=m.shop_id
            WHERE m.id=? AND m.withdrawn_at IS NULL AND s.status='active' AND (
                EXISTS (SELECT 1 FROM storefront_live l JOIN storefront_revisions r ON r.id=l.revision_id
                    WHERE l.shop_id=m.shop_id AND r.cover_id=m.id)
                OR EXISTS (SELECT 1 FROM product_release_media rm JOIN products p ON p.release_id=rm.release_id
                    WHERE rm.media_id=m.id AND p.shop_id=m.shop_id AND p.status='active')
                OR EXISTS (SELECT 1 FROM product_release_details d JOIN products p ON p.release_id=d.release_id
                    WHERE d.media_id=m.id AND p.shop_id=m.shop_id AND p.status='active'))", [$media]);
    }

    public function saveStorefront(int $merchant, int $base, string $slug, string $title, string $description,
        ?int $cover, array $sections): int
    {
        $slug = strtolower(trim($slug));
        $title = trim($title);
        $description = trim($description);
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,46}[a-z0-9]$/D', $slug) || !preg_match('/^.{1,100}$/usD', $title)
            || !preg_match('/^.{0,600}$/usD', $description) || count($sections) > 5) {
            throw new RuleViolation('请检查店铺标题、短地址、介绍及分组数量。');
        }
        return $this->transaction(function () use ($merchant, $base, $slug, $title, $description, $cover, $sections): int {
            $shop = $this->lockMerchantCatalog($merchant);
            $latest = $this->latestStorefront($shop, true);
            if ((int) ($latest['id'] ?? 0) !== $base) {
                throw new RuleViolation('店铺已有更新版本，请刷新后再编辑。');
            }
            $this->requireOwnedMedia($shop, $cover === null ? [] : [$cover], [$latest['cover_id'] ?? null]);
            $this->requireAvailableStorefrontSlug($shop, $slug);
            $sections = $this->storefrontSections($shop, $sections);
            $revision = $this->insert("INSERT INTO storefront_revisions
                (shop_id,slug,title,description,cover_id,sections,state,updated_by) VALUES (?,?,?,?,?,?,'draft',?)",
                [$shop, $slug, $title, $description, $cover, json_encode($sections, JSON_THROW_ON_ERROR), $merchant]);
            $this->audit($merchant, 'storefront.draft_saved', $revision, ['shop_id' => $shop]);
            return $revision;
        });
    }

    private function storefrontSections(int $shop, array $sections): array
    {
        $result = [];
        foreach ($sections as $section) {
            $name = $section['name'] ?? '';
            $products = $section['products'] ?? [];
            if (!is_string($name) || !preg_match('/^.{0,40}$/usD', $name) || !is_array($products)
                || count($products) > 12 || count(array_unique($products, SORT_REGULAR)) !== count($products)) {
                throw new RuleViolation('每个店内分组最多选 12 种不同的商品，并填写分组名称。');
            }
            if (trim($name) === '' && $products === []) {
                continue;
            }
            if (trim($name) === '' || $products === []) {
                throw new RuleViolation('请同时选择店内分组商品和名称。');
            }
            $name = trim($name);
            if (isset($result[$name])) {
                throw new RuleViolation('店内分组名称不可重复。');
            }
            foreach ($products as $product) {
                if (!is_int($product) || !$this->one('SELECT id FROM products WHERE id=? AND shop_id=?', [$product, $shop])) {
                    throw new RuleViolation('只能推荐本店商品。');
                }
            }
            $result[$name] = ['name' => $name, 'products' => array_values($products)];
        }
        return array_values($result);
    }

    public function submitStorefront(int $merchant, int $revision): void
    {
        $this->transaction(function () use ($merchant, $revision): void {
            $shop = $this->lockMerchantCatalog($merchant);
            $latest = $this->latestStorefront($shop, true);
            if ((int) ($latest['id'] ?? 0) !== $revision || !in_array($latest['state'] ?? '', ['draft', 'pending'], true)) {
                throw new RuleViolation('请提交当前的店铺草稿。');
            }
            if ($latest['state'] === 'draft') {
                $this->requireAvailableStorefrontSlug($shop, $latest['slug']);
                $this->withdrawPendingStorefront($merchant, $shop);
                $live = $this->one('SELECT revision_id FROM storefront_live WHERE shop_id=? FOR UPDATE', [$shop]);
                $base = $live['revision_id'] ?? null;
                $this->query("UPDATE storefront_revisions SET state='pending',review_base_id=? WHERE id=?", [$base, $revision]);
                $this->audit($merchant, 'storefront.submitted', $revision, ['shop_id' => $shop, 'based_on' => $base]);
            }
        });
    }

    public function withdrawStorefrontReview(int $merchant, int $revision): void
    {
        $this->transaction(function () use ($merchant, $revision): void {
            $this->withdrawPendingStorefront($merchant, $this->lockMerchantCatalog($merchant), $revision);
        });
    }

    private function withdrawPendingStorefront(int $merchant, int $shop, ?int $expected = null): void
    {
        $pending = $this->one('SELECT id FROM storefront_revisions WHERE pending_shop_id=? FOR UPDATE', [$shop]);
        if ($expected !== null && (int) ($pending['id'] ?? 0) !== $expected) {
            throw new RuleViolation('待审店面版本已变化，请刷新页面。');
        }
        if ($pending) {
            $this->query("UPDATE storefront_revisions SET state='withdrawn' WHERE id=?", [$pending['id']]);
            $this->audit($merchant, 'storefront.withdrawn', (int) $pending['id'], ['shop_id' => $shop]);
        }
    }

    public function reviewStorefront(
        int $admin, int $revision, bool $approve, string $reason, array $fields = [], bool $needsChanges = false,
    ): void {
        $this->actor($admin, 'admin');
        try {
            $this->transaction(function () use ($admin, $revision, $approve, $reason, $fields, $needsChanges): void {
                $identity = $this->one('SELECT shop_id FROM storefront_revisions WHERE id=?', [$revision]);
                if (!$identity) {
                    throw new RuleViolation('店面版本不存在。');
                }
                $shop = (int) $identity['shop_id'];
                $status = $this->one('SELECT status FROM shops WHERE id=? FOR UPDATE', [$shop]);
                $row = $this->one('SELECT * FROM storefront_revisions WHERE id=? FOR UPDATE', [$revision]);
                $decision = $approve ? 'approved' : ($needsChanges ? 'needs_changes' : 'rejected');
                if ($this->sameReviewDecision($row, $admin, $decision, $reason, $fields)) {
                    return;
                }
                if ($row['state'] !== 'pending') {
                    throw new RuleViolation('此店面版本目前为' . self::CATALOG_RELEASE_STATES[$row['state']] . '，请刷新审核列表。');
                }
                [$reason, $fields] = $this->validatedReviewNotes($decision, $reason, $fields, self::STOREFRONT_REVIEW_FIELDS);
                $live = $this->one('SELECT revision_id FROM storefront_live WHERE shop_id=? FOR UPDATE', [$shop]);
                if (($live['revision_id'] ?? null) !== $row['review_base_id']) {
                    throw new RuleViolation('已发布店面版本已变化，请由商家重新提交。');
                }
                $comparison = $this->compareStorefrontReviewVersion($this->storefrontReviewVersion($revision));
                if ($approve) {
                    if ($status['status'] !== 'active') {
                        throw new RuleViolation('店铺恢复营业后才能发布店面。');
                    }
                    $this->requireAvailableStorefrontSlug($shop, $row['slug']);
                    if ($live) {
                        $this->query('UPDATE storefront_live SET slug=?,revision_id=? WHERE shop_id=?', [$row['slug'], $revision, $shop]);
                    } else {
                        $this->query('INSERT INTO storefront_live (shop_id,slug,revision_id) VALUES (?,?,?)', [$shop, $row['slug'], $revision]);
                    }
                }
                $this->query('UPDATE storefront_revisions SET state=?,reviewed_by=?,review_reason=?,review_fields=?,reviewed_at=UTC_TIMESTAMP() WHERE id=?',
                    [$decision, $admin, $reason, json_encode($fields, JSON_THROW_ON_ERROR), $revision]);
                $this->audit($admin, 'storefront.reviewed', $revision,
                    ['shop_id' => $shop, 'state' => $decision, 'based_on' => $row['review_base_id'],
                        'changed_fields' => $this->changedCatalogReviewFields($comparison['before'], $comparison['after']), 'fields' => $fields]);
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('短地址已被占用，请商家修改后重新提交。');
            }
            throw $error;
        }
    }

    private function requireAvailableStorefrontSlug(int $shop, string $slug): void
    {
        if ($this->one('SELECT shop_id FROM storefront_live WHERE slug=? AND shop_id<>?', [$slug, $shop])) {
            throw new RuleViolation('短地址已被其他店铺使用。');
        }
    }

    private function latestStorefront(int $shop, bool $lock = false): ?array
    {
        return $this->one('SELECT * FROM storefront_revisions WHERE shop_id=? ORDER BY id DESC LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''), [$shop]);
    }

    public function merchantStorefront(int $merchant): array
    {
        $actor = $this->shopActor($merchant, 'catalog');
        $shop = (int) $actor['shop_id'];
        return ['draft' => $this->latestStorefront($shop),
            'live' => $this->one('SELECT slug,revision_id FROM storefront_live WHERE shop_id=?', [$shop]),
            'pending' => $this->one('SELECT id FROM storefront_revisions WHERE pending_shop_id=?', [$shop]),
            'review' => $this->one('SELECT id,state,review_reason,review_fields FROM storefront_revisions
                WHERE shop_id=? AND reviewed_at IS NOT NULL ORDER BY reviewed_at DESC,id DESC LIMIT 1', [$shop])];
    }

    public function pendingStorefronts(int $admin): array
    {
        $this->actor($admin, 'admin');
        return $this->rows("SELECT r.*,s.name AS registry_name,m.alt AS cover_alt FROM storefront_revisions r
            JOIN shops s ON s.id=r.shop_id LEFT JOIN storefront_media m ON m.id=r.cover_id
            WHERE r.state='pending' ORDER BY r.id LIMIT 100");
    }

    public function storefrontReviewComparison(int $admin, int $revision): array
    {
        $this->actor($admin, 'admin');
        $proposal = $this->storefrontReviewVersion($revision);
        return ($proposal['state'] ?? null) === 'pending' ? $this->compareStorefrontReviewVersion($proposal) : [];
    }

    private function storefrontReviewVersion(int $revision): ?array
    {
        return $this->one('SELECT r.*,m.alt AS cover_alt,m.withdrawn_at AS cover_withdrawn_at FROM storefront_revisions r
            LEFT JOIN storefront_media m ON m.id=r.cover_id WHERE r.id=?', [$revision]);
    }

    private function compareStorefrontReviewVersion(array $proposal): array
    {
        $base = $proposal['review_base_id'];
        $published = $base === null ? null : $this->storefrontReviewVersion($base);
        return ['base' => $base, 'before' => $published ? $this->storefrontReviewValues($published) : [],
            'after' => $this->storefrontReviewValues($proposal), 'template' => null];
    }

    private function storefrontReviewValues(array $revision): array
    {
        $rows = [];
        foreach (self::STOREFRONT_REVIEW_FIELDS as $key => $label) {
            $value = $revision[$key];
            $rows[$key] = ['key' => $key, 'label' => $label, 'value' => match ($key) {
                'cover_id' => $value === null ? '' : '#' . $value . ' ' . $revision['cover_alt'],
                'sections' => implode("\n", array_map(static fn(array $section): string => $section['name'] . ' · 商品 '
                    . implode('、', array_map(static fn(int $id): string => '#' . $id, $section['products'])),
                    json_decode($value, true, 512, JSON_THROW_ON_ERROR))),
                default => $value,
            }];
            if ($key === 'cover_id' && $value !== null) {
                $rows[$key]['media'] = ['id' => $value, 'alt' => $revision['cover_alt'], 'withdrawn_at' => $revision['cover_withdrawn_at']];
            }
        }
        return $rows;
    }

    public static function storefrontReviewNoteLabels(): array
    {
        return self::STOREFRONT_REVIEW_FIELDS;
    }

    public function publishedStorefront(string $slug): ?array
    {
        return $this->one("SELECT r.*,m.alt AS cover_alt,m.withdrawn_at AS cover_withdrawn_at
            FROM storefront_live l JOIN storefront_revisions r ON r.id=l.revision_id
            JOIN shops s ON s.id=l.shop_id LEFT JOIN storefront_media m ON m.id=r.cover_id
            WHERE l.slug=? AND s.status='active'", [$slug]);
    }

    public function catalogShops(): array
    {
        return $this->rows("SELECT s.id,COALESCE(r.title,s.name) AS name FROM shops s
            LEFT JOIN storefront_live l ON l.shop_id=s.id LEFT JOIN storefront_revisions r ON r.id=l.revision_id
            WHERE s.status='active' AND EXISTS (SELECT 1 FROM products p WHERE p.shop_id=s.id AND p.status='active')
            ORDER BY name,s.id");
    }

    public function catalogPickupLocations(?int $shop = null): array
    {
        return $this->rows("SELECT l.id,l.name,l.opening_hours,s.name AS shop_name FROM pickup_locations l JOIN shops s ON s.id=l.shop_id
            WHERE l.enabled=1 AND s.status='active'" . ($shop === null ? '' : ' AND l.shop_id=?') . ' ORDER BY s.name,l.name,l.id',
            $shop === null ? [] : [$shop]);
    }

    public function storefrontSectionProducts(int $shop, array $sections): array
    {
        $ids = array_unique(array_merge([], ...array_column($sections, 'products')));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        return array_column($this->visibleCatalogProducts(['p.shop_id=?', "p.id IN ($placeholders)"], [$shop, ...$ids]), null, 'id');
    }

    private function requireOwnedMedia(int $shop, array $media, array $existing = []): void
    {
        foreach ($media as $id) {
            $asset = is_int($id) ? $this->one('SELECT withdrawn_at FROM storefront_media WHERE id=? AND shop_id=?', [$id, $shop]) : null;
            if (!$asset) {
                throw new RuleViolation('素材不存在或不属于本店。');
            }
            if ($asset['withdrawn_at'] !== null && !in_array($id, $existing, true)) {
                throw new RuleViolation('该图片已撤回，请选择本店其他可用图片。');
            }
        }
    }

    public function releaseMedia(int $release): array
    {
        return $this->rows('SELECT m.id,m.alt,m.width,m.height,m.withdrawn_at FROM product_release_media rm
            JOIN storefront_media m ON m.id=rm.media_id WHERE rm.release_id=? ORDER BY rm.position', [$release]);
    }
}
