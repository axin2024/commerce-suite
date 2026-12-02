<?php

declare(strict_types=1);

trait CatalogOperations
{
    public function createCategory(int $admin, string $name): int
    {
        $this->actor($admin, 'admin');
        $name = trim($name);
        if ($name === '' || strlen($name) > 80) {
            throw new RuleViolation('请填写有效的分类名称。');
        }
        try {
            return $this->transaction(function () use ($admin, $name): int {
                $id = $this->insert('INSERT INTO product_categories (name) VALUES (?)', [$name]);
                $this->audit($admin, 'catalog.category_created', $id, ['name' => $name]);
                return $id;
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('分类名称已存在。');
            }
            throw $error;
        }
    }

    public function categories(): array
    {
        return $this->rows('SELECT id,name FROM product_categories ORDER BY name,id');
    }

    public function submitSku(
        int $merchant, int $product, string $sku, string $name, int $price, int $stock,
        int $category, string $family, string $color, string $size, bool $delivery, bool $pickup, int $baseRevision = 0,
        ?int $memberPrice = null, ?array $media = null, ?array $attributes = null, bool $draft = false, int $origin = 0,
        ?array $detailBlocks = null,
    ): int {
        $sku = trim($sku);
        $name = trim($name);
        $family = trim($family);
        $color = trim($color);
        $size = trim($size);
        if (!preg_match('/^[a-z0-9_-]{1,64}$/iD', $sku) || $name === '' || strlen($name) > 160
            || $family === '' || strlen($family) > 160 || strlen($color) > 40 || strlen($size) > 40
            || $price < 1 || $price > 100_000_000 || $stock < 0 || $stock > 1_000_000_000 || (!$delivery && !$pickup)
            || ($memberPrice !== null && ($memberPrice < 1 || $memberPrice > $price))
            || ($media !== null && (count($media) > 6 || count(array_unique($media, SORT_REGULAR)) !== count($media)))) {
            throw new RuleViolation('请检查 SKU、名称、规格、售价、库存和销售渠道。');
        }
        try {
            return $this->transaction(function () use ($merchant, $product, $sku, $name, $price, $stock, $category,
                $family, $color, $size, $delivery, $pickup, $baseRevision, $memberPrice, $media, $attributes, $draft, $origin, $detailBlocks): int {
                $shop = $this->lockMerchantCatalog($merchant);
                $this->lockAttributeCategory($category);
                $live = null;
                $latest = null;
                if ($product) {
                    $current = $this->one('SELECT sku,release_id FROM products WHERE id=? AND shop_id=? FOR UPDATE', [$product, $shop]);
                    if (!$current || $current['sku'] !== $sku) {
                        throw new RuleViolation('商品不存在或 SKU 已锁定。');
                    }
                    $latest = $this->one('SELECT id,state,draft_origin_id FROM product_releases WHERE product_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$product]);
                    if ($baseRevision !== (int) ($latest['id'] ?? 0)) {
                        throw new RuleViolation('商品已有更新版本，请刷新后再提交。');
                    }
                    $live = $current['release_id'];
                    if (!$draft) {
                        $this->withdrawPendingSku($merchant, $product);
                    }
                } else {
                    if ($baseRevision !== 0) {
                        throw new RuleViolation('新商品不能引用已有商品版本。');
                    }
                    $product = $this->insert('INSERT INTO products (shop_id,sku,name,price,stock) VALUES (?,?,?,?,?)',
                        [$shop, $sku, $name, $price, $stock]);
                    $this->query('INSERT INTO warehouse_stock (product_id,warehouse_id,stock) VALUES (?,?,?)',
                        [$product, $this->mainWarehouse($shop), $stock]);
                }
                $familyRow = $this->one('SELECT id FROM product_families WHERE shop_id=? AND name=? FOR SHARE', [$shop, $family]);
                $familyId = $familyRow['id'] ?? $this->insert('INSERT INTO product_families (shop_id,name) VALUES (?,?)', [$shop, $family]);
                if ($origin && (!$draft || !$this->one("SELECT id FROM product_releases WHERE id=? AND product_id=?
                    AND family_id=? AND category_id=? AND state IN ('approved','legacy')", [$origin, $product, $familyId, $category]))) {
                    throw new RuleViolation('只能从本商品已发布且分类完整的版本生成回滚草稿。');
                }
                $rollbackOrigin = $origin ?: (($latest['state'] ?? null) === 'approved' ? null : ($latest['draft_origin_id'] ?? null));
                $id = $this->insert("INSERT INTO product_releases
                    (product_id,family_id,category_id,name,price,color,size,delivery,pickup,state,submitted_by,member_price,review_base_id,draft_origin_id)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                    [$product, $familyId, $category, $name, $price, $color, $size, (int) $delivery, (int) $pickup,
                        $draft ? 'draft' : 'pending', $merchant, $memberPrice, $draft ? null : $live, $rollbackOrigin]);
                $this->saveReleaseAttributes($id, (int) $familyId, $category, $baseRevision, $attributes, $draft, $origin);
                $mediaSource = $origin ?: $baseRevision;
                $this->saveReleaseDetailBlocks($id, $shop, $mediaSource, $detailBlocks);
                if ($media === null && $mediaSource) {
                    $this->query('INSERT INTO product_release_media (release_id,position,media_id)
                        SELECT ?,position,media_id FROM product_release_media WHERE release_id=?', [$id, $mediaSource]);
                }
                if ($media !== null) {
                    $this->requireOwnedMedia($shop, $media, $mediaSource ? array_column($this->releaseMedia($mediaSource), 'id') : []);
                }
                foreach (array_values($media ?? []) as $position => $mediaId) {
                    $this->query('INSERT INTO product_release_media (release_id,position,media_id) VALUES (?,?,?)',
                        [$id, $position + 1, $mediaId]);
                }
                $this->audit($merchant, $draft ? 'catalog.draft_saved' : 'catalog.release_submitted', $id,
                    ['product_id' => $product, 'based_on' => $draft ? $baseRevision : $live, 'rollback_origin' => $rollbackOrigin]);
                return $id;
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('店铺内已存在该 SKU，或有其他版本正在处理。');
            }
            throw $error;
        }
    }

    public function reviewSku(int $admin, int $release, bool $approve, string $reason = '', array $fields = [], bool $needsChanges = false): int
    {
        $this->actor($admin, 'admin');
        return $this->transaction(function () use ($admin, $release, $approve, $reason, $fields, $needsChanges): int {
            $identity = $this->one('SELECT p.shop_id,r.product_id FROM product_releases r
                JOIN products p ON p.id=r.product_id WHERE r.id=?', [$release]);
            if (!$identity) {
                throw new RuleViolation('发布版本不存在。');
            }
            $product = (int) $identity['product_id'];
            $this->one('SELECT id FROM shops WHERE id=? FOR UPDATE', [$identity['shop_id']]);
            $proposal = $this->one('SELECT * FROM product_releases WHERE id=? FOR UPDATE', [$release]);
            $decision = $approve ? 'approved' : ($needsChanges ? 'needs_changes' : 'rejected');
            if ($this->sameReviewDecision($proposal, $admin, $decision, $reason, $fields)) {
                return $product;
            }
            if ($proposal['state'] !== 'pending') {
                throw new RuleViolation('此版本目前为' . self::CATALOG_RELEASE_STATES[$proposal['state']] . '，请刷新审核列表。');
            }
            $comparison = $this->compareSkuReviewVersion($this->skuReviewVersion($release), $proposal['review_base_id']);
            [$reason, $fields] = $this->validatedReviewNotes($decision, $reason, $fields,
                array_column($comparison['after'] + $comparison['before'], 'label', 'key'));
            $current = $this->one('SELECT release_id FROM products WHERE id=? FOR UPDATE', [$product]);
            if ($current['release_id'] !== $proposal['review_base_id']) {
                throw new RuleViolation('在售版本已变化，请由商家重新提交。');
            }
            if ($approve) {
                $this->checkReleaseAttributes($release, $proposal, true);
                $duplicate = $this->one("SELECT p.id FROM product_releases r JOIN products p ON p.release_id=r.id
                    WHERE r.family_id=? AND r.color=? AND r.size=? AND p.status='active' AND p.id<>? FOR SHARE",
                    [$proposal['family_id'], $proposal['color'], $proposal['size'], $product]);
                if ($duplicate) {
                    throw new RuleViolation('同系列已有相同规格的在售 SKU。');
                }
                $this->query("UPDATE products SET release_id=?,name=?,price=?,status='active' WHERE id=?",
                    [$release, $proposal['name'], $proposal['price'], $product]);
            }
            $this->query('UPDATE product_releases SET state=?,review_reason=?,review_fields=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=?',
                [$decision, $reason, json_encode($fields, JSON_THROW_ON_ERROR), $admin, $release]);
            $this->audit($admin, 'catalog.release_reviewed', $release, ['product_id' => $product, 'decision' => $decision,
                'based_on' => $proposal['review_base_id'], 'changed_fields' => $this->changedCatalogReviewFields($comparison['before'], $comparison['after']),
                'fields' => $fields]);
            return $product;
        });
    }

    public function unlistSku(int $merchant, int $product): void
    {
        $this->transaction(function () use ($merchant, $product): void {
            $shop = $this->lockMerchantCatalog($merchant);
            $current = $this->one('SELECT status,release_id FROM products WHERE id=? AND shop_id=? FOR UPDATE', [$product, $shop]);
            if (!$current) {
                throw new RuleViolation('商品不存在。');
            }
            $this->withdrawPendingSku($merchant, $product);
            if ($current['status'] !== 'archived') {
                $this->query("UPDATE products SET status='archived' WHERE id=?", [$product]);
                $this->audit($merchant, 'catalog.sku_unlisted', $product, ['release_id' => $current['release_id']]);
            }
        });
    }

    private function lockMerchantCatalog(int $merchant): int
    {
        $actor = $this->shopActor($merchant, 'catalog');
        $shop = $this->one('SELECT status FROM shops WHERE id=? FOR UPDATE', [$actor['shop_id']]);
        if (!in_array($shop['status'] ?? null, ['active', 'suspended'], true)) {
            throw new RuleViolation('店铺通过审核后可维护商品。');
        }
        return (int) $actor['shop_id'];
    }

    public function merchantCatalog(int $merchant): array
    {
        $actor = $this->shopActor($merchant, 'catalog');
        return $this->rows("SELECT p.*, r.id AS latest_id,r.name AS proposed_name,r.price AS proposed_price,
            r.category_id,r.color,r.size,r.delivery,r.pickup,r.member_price,r.state AS review_state,r.review_reason,
            r.draft_origin_id,f.name AS family_name,pending.id AS pending_release,review.id AS decided_release,
            review.state AS decision_state,review.review_reason AS decision_reason,review.review_fields AS decision_fields
            FROM products p LEFT JOIN product_releases r ON r.id=(
                SELECT id FROM product_releases WHERE product_id=p.id ORDER BY id DESC LIMIT 1
            )
            LEFT JOIN product_families f ON f.id=r.family_id
            LEFT JOIN product_releases pending ON pending.pending_product_id=p.id
            LEFT JOIN product_releases review ON review.id=(
                SELECT id FROM product_releases WHERE product_id=p.id AND reviewed_at IS NOT NULL ORDER BY reviewed_at DESC,id DESC LIMIT 1
            ) WHERE p.shop_id=? ORDER BY p.id DESC LIMIT 100", [$actor['shop_id']]);
    }

    public function catalog(string $search = '', ?int $category = null, string $channel = '', string $sort = '', array $filters = []): array
    {
        [$where, $args] = $this->catalogCriteria($search, $category, $channel, $filters);
        return $this->visibleCatalogProducts($where, $args, $sort);
    }

    /**
     * Page matching series before loading their matching variants. A product with
     * no series is its own group. The sort anchor includes a globally unique SKU ID.
     */
    public function publicCatalogPage(string $search, ?int $category, string $channel, string $sort, array $filters, string $cursor = ''): array
    {
        $attributeFields = $this->searchableCategoryFields($category);
        [$where, $args] = $this->catalogCriteria($search, $category, $channel, $filters, $attributeFields);
        ksort($filters);
        $queryKey = substr(hash('sha256', serialize([$search, $category, $channel, $sort, $filters])), 0, 24);
        $anchor = null;
        if (preg_match('/^([a-f0-9]{24})\.(next|prev)\.(\d{1,18})\.(\d{1,18})$/D', $cursor, $parts) && $parts[1] === $queryKey) {
            $anchor = ['direction' => $parts[2], 'key' => (int) $parts[3], 'id' => (int) $parts[4]];
        }
        $backward = ($anchor['direction'] ?? null) === 'prev';
        $byPrice = in_array($sort, ['price-asc', 'price-desc'], true);
        $variantOrder = $byPrice ? 'p.price, p.id DESC' : 'p.id DESC';
        $firstDirection = ($sort === 'price-asc') !== $backward ? 'ASC' : 'DESC';
        $idDirection = $backward ? 'ASC' : 'DESC';
        $firstOp = $firstDirection === 'ASC' ? '>' : '<';
        $idOp = $idDirection === 'ASC' ? '>' : '<';
        $keyField = $byPrice ? 'price' : 'newest_id';
        $predicate = $anchor ? " AND ($keyField $firstOp ? OR ($keyField = ? AND id $idOp ?))
            AND EXISTS (SELECT 1 FROM matched a WHERE a.variant_rank=1 AND a.$keyField=? AND a.id=?)" : '';
        if ($anchor) {
            array_push($args, $anchor['key'], $anchor['key'], $anchor['id'], $anchor['key'], $anchor['id']);
        }
        array_unshift($where, "p.status='active'", "s.status='active'");
        $filterSql = implode(' AND ', $where);
        $source = $this->catalogProductSource();
        $projection = $this->catalogProductFields();
        $pageSize = 24;
        $fetchSize = $pageSize + 1;
        $rows = $this->rows("WITH matched AS (
            SELECT p.id, p.price, p.shop_id, COALESCE(r.family_id, 0) AS series_id,
                IF(r.family_id IS NULL, p.id, 0) AS singleton_id,
                ROW_NUMBER() OVER (PARTITION BY p.shop_id, r.family_id, IF(r.family_id IS NULL, p.id, 0)
                    ORDER BY (p.stock>p.reserved) DESC, $variantOrder) AS variant_rank,
                MAX(p.id) OVER (PARTITION BY p.shop_id, r.family_id, IF(r.family_id IS NULL, p.id, 0)) AS newest_id
            $source WHERE $filterSql
        ), series_page AS (
            SELECT id, shop_id, series_id, singleton_id, $keyField AS page_key FROM matched
            WHERE variant_rank=1$predicate ORDER BY $keyField $firstDirection, id $idDirection LIMIT $fetchSize
        )
        SELECT totals.series_total, found.* FROM (SELECT COUNT(*) AS series_total FROM matched WHERE variant_rank=1) totals
        LEFT JOIN (
            SELECT $projection, sp.id AS page_id, sp.page_key, m.variant_rank
            $source
            JOIN matched m ON m.id=p.id
            JOIN series_page sp ON m.shop_id=sp.shop_id AND m.series_id=sp.series_id AND m.singleton_id=sp.singleton_id
        ) found ON TRUE ORDER BY found.page_key $firstDirection, found.page_id $idDirection, found.variant_rank", $args);
        $groups = [];
        foreach ($rows as $row) {
            if ($row['page_id'] !== null) {
                $groups[$row['page_id']][] = $row;
            }
        }
        $groups = array_values($groups);
        $more = count($groups) > $pageSize;
        if ($more) {
            array_pop($groups);
        }
        if ($backward) {
            $groups = array_reverse($groups);
        }
        if (!$groups && $anchor) {
            return array_replace($this->publicCatalogPage($search, $category, $channel, $sort, $filters), ['reset' => true]);
        }
        $link = static fn(string $direction, array $group): string =>
            $queryKey . '.' . $direction . '.' . $group[0]['page_key'] . '.' . $group[0]['page_id'];
        return [
            'products' => array_merge(...$groups),
            'total' => (int) $rows[0]['series_total'],
            'facets' => $this->catalogFacets($search, $category, $channel, $filters, $attributeFields),
            'previous' => $groups && ($backward ? $more : $anchor !== null) ? $link('prev', $groups[0]) : '',
            'next' => $groups && ($backward || $more) ? $link('next', $groups[count($groups) - 1]) : '',
            'reset' => $cursor !== '' && $anchor === null,
        ];
    }

    private function catalogCriteria(string $search, ?int $category, string $channel, array $filters, ?array $attributeFields = null): array
    {
        $where = [];
        $args = [];
        if (isset($filters['purpose'])) {
            $venue = $this->currentVenue();
            $matches = [];
            foreach (json_decode($venue['sections'] ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $shelf) {
                if ($shelf['name'] === $filters['purpose']) {
                    $matches = array_merge($matches, $shelf['products']);
                }
            }
            if (!$matches) {
                return [['1=0'], []];
            }
            $where[] = 'p.id IN (' . implode(',', array_fill(0, count($matches), '?')) . ')';
            $args = $matches;
        }
        foreach (preg_split('/\s+/u', trim($search), 8, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $pattern = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(p.name LIKE ? ESCAPE '!' OR p.sku LIKE ? ESCAPE '!' OR f.name LIKE ? ESCAPE '!'
                OR r.color LIKE ? ESCAPE '!' OR r.size LIKE ? ESCAPE '!' OR s.name LIKE ? ESCAPE '!' OR sr.title LIKE ? ESCAPE '!')";
            array_push($args, ...array_fill(0, 7, $pattern));
        }
        if ($category !== null) {
            $where[] = 'r.category_id=?';
            $args[] = $category;
        }
        if ($channel === 'web' || $channel === 'store') {
            $where[] = $channel === 'web' ? 'r.delivery=1' : 'r.pickup=1';
        }
        $fulfillment = array_intersect((array) ($filters['fulfillment'] ?? []), ['web', 'store']);
        if ($fulfillment) {
            $predicates = ['web' => 'r.delivery=1', 'store' => 'r.pickup=1'];
            $where[] = '(' . implode(' OR ', array_map(static fn(string $key): string => $predicates[$key], $fulfillment)) . ')';
        }
        foreach (['shop' => 'p.shop_id=?', 'min' => 'p.price>=?', 'max' => 'p.price<=?'] as $field => $predicate) {
            if (isset($filters[$field])) {
                $where[] = $predicate;
                $args[] = $filters[$field];
            }
        }
        foreach (['size', 'color'] as $field) {
            $values = array_values((array) ($filters[$field] ?? []));
            if ($values) {
                $where[] = 'r.' . $field . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')';
                array_push($args, ...$values);
            }
        }
        if (!empty($filters['attrs'])) {
            $attributeFields ??= $this->searchableCategoryFields($category);
            foreach (array_intersect_key($filters['attrs'], $attributeFields) as $key => $selected) {
                $field = $attributeFields[$key];
                $values = array_filter(array_map(fn($value): ?string => $this->categoryFacetValue($field, $value),
                    (array) $selected), static fn(?string $value): bool => $value !== null);
                if (!$values) {
                    return [['1=0'], []];
                }
                $where[] = 'EXISTS (SELECT 1 FROM catalog_release_attribute_values av WHERE av.release_id=r.id
                    AND av.attribute_key=? AND av.value_type=? AND av.filter_value IN ('
                    . implode(',', array_fill(0, count($values), '?')) . '))';
                array_push($args, $key, $field['type'], ...$values);
            }
        }
        if (!empty($filters['available'])) {
            $where[] = 'p.stock>p.reserved';
        }
        if (isset($filters['pickup_location'])) {
            $where[] = 'r.pickup=1 AND EXISTS (SELECT 1 FROM pickup_locations pl JOIN warehouse_stock ws
                ON ws.warehouse_id=pl.warehouse_id AND ws.product_id=p.id
                WHERE pl.id=? AND pl.shop_id=p.shop_id AND pl.enabled=1 AND ws.stock>ws.reserved)';
            $args[] = $filters['pickup_location'];
        }
        return [$where, $args];
    }

    private function catalogFacets(string $search, ?int $category, string $channel, array $filters, array $attributeFields): array
    {
        $facets = [];
        $source = $this->catalogProductSource();
        foreach (['size' => '尺码', 'color' => '颜色', 'fulfillment' => '履约方式'] as $key => $label) {
            $others = $filters;
            unset($others[$key]);
            [$where, $args] = $this->catalogCriteria($search, $category, $key === 'fulfillment' ? '' : $channel, $others, $attributeFields);
            array_push($where, "p.status='active'", "s.status='active'");
            $series = 'p.shop_id, COALESCE(r.family_id,0), IF(r.family_id IS NULL,p.id,0)';
            $predicate = implode(' AND ', $where);
            if ($key === 'fulfillment') {
                $rows = $this->rows("SELECT variants.code AS value, COUNT(DISTINCT $series) AS count
                    $source JOIN (SELECT 'web' AS code UNION ALL SELECT 'store') variants
                    ON (variants.code='web' AND r.delivery=1) OR (variants.code='store' AND r.pickup=1)
                    WHERE $predicate GROUP BY variants.code", $args);
                $counts = array_column($rows, 'count', 'value');
                $rows = [['value' => 'web', 'count' => $counts['web'] ?? 0, 'label' => '配送'],
                    ['value' => 'store', 'count' => $counts['store'] ?? 0, 'label' => '门店自提']];
            } else {
                $rows = $this->rows("SELECT r.$key AS value,COUNT(DISTINCT $series) AS count $source
                    WHERE $predicate AND r.$key<>'' GROUP BY r.$key ORDER BY count DESC, value LIMIT 24", $args);
            }
            $facets[$key] = ['label' => $label, 'options' => $rows];
        }
        foreach ($attributeFields as $key => $field) {
            $others = $filters;
            unset($others['attrs'][$key]);
            [$where, $args] = $this->catalogCriteria($search, $category, $channel, $others, $attributeFields);
            array_push($where, "p.status='active'", "s.status='active'", 'av.attribute_key=?', 'av.value_type=?');
            array_push($args, $key, $field['type']);
            if ($field['type'] === 'enum') {
                $where[] = 'av.filter_value IN (' . implode(',', array_fill(0, count($field['options']), '?')) . ')';
                array_push($args, ...$field['options']);
            } elseif ($field['type'] === 'length') {
                $factor = self::LENGTH_UNITS[$field['unit']];
                array_push($where, 'MOD(CAST(av.filter_value AS UNSIGNED), ?)=0', 'CAST(av.filter_value AS UNSIGNED)<?');
                array_push($args, intdiv($factor, 10_000), $factor * 1_000_000);
            }
            $predicate = implode(' AND ', $where);
            $rows = $this->rows("SELECT av.filter_value AS value,
                    COUNT(DISTINCT p.shop_id,COALESCE(r.family_id,0),IF(r.family_id IS NULL,p.id,0)) AS count
                $source JOIN catalog_release_attribute_values av ON av.release_id=r.id
                WHERE $predicate GROUP BY av.filter_value ORDER BY count DESC, value LIMIT 24", $args);
            if ($field['type'] === 'length') {
                foreach ($rows as &$row) {
                    $row['label'] = self::displayLength((int) $row['value'], $field['unit']) . ' ' . $field['unit'];
                }
                unset($row);
            }
            $selectionLabels = [];
            foreach ((array) ($filters['attrs'][$key] ?? []) as $selected) {
                $valid = $this->categoryFacetValue($field, $selected);
                if ($valid !== null && $field['type'] === 'length') {
                    $selectionLabels[$valid] = self::displayLength((int) $valid, $field['unit']) . ' ' . $field['unit'];
                }
            }
            $facets['attrs'][$key] = ['label' => $field['label'], 'type' => $field['type'], 'unit' => $field['unit'],
                'selection_labels' => $selectionLabels, 'options' => $rows];
        }
        return $facets;
    }

    public function catalogProduct(int $id): ?array
    {
        return $this->visibleCatalogProducts(['p.id=?'], [$id])[0] ?? null;
    }

    public function availablePickupForProduct(int $id): array
    {
        return $this->rows("SELECT l.id,l.name,l.address,l.opening_hours,w.stock-w.reserved AS available FROM products p
            JOIN shops s ON s.id=p.shop_id AND s.status='active'
            JOIN product_releases r ON r.id=p.release_id AND r.pickup=1
            JOIN pickup_locations l ON l.shop_id=p.shop_id AND l.enabled=1
            JOIN warehouse_stock w ON w.product_id=p.id AND w.warehouse_id=l.warehouse_id
            WHERE p.id=? AND p.status='active' AND w.stock>w.reserved ORDER BY l.name,l.id", [$id]);
    }

    public function catalogPickupStock(int $shop, array $products): array
    {
        if (!$products) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($products), '?'));
        $balances = $this->rows("SELECT p.id AS product_id,l.id AS location_id,b.stock-b.reserved AS available
            FROM pickup_locations l JOIN warehouse_stock b ON b.warehouse_id=l.warehouse_id AND b.stock>b.reserved
            JOIN products p ON p.id=b.product_id AND p.shop_id=l.shop_id AND p.status='active'
            JOIN product_releases r ON r.id=p.release_id AND r.pickup=1
            JOIN shops s ON s.id=l.shop_id AND s.status='active'
            WHERE l.shop_id=? AND l.enabled=1 AND p.id IN ($placeholders)", [$shop, ...$products]);
        $stock = [];
        foreach ($balances as $balance) {
            $stock[$balance['product_id']]['store:' . $balance['location_id']] = (int) $balance['available'];
        }
        return $stock;
    }

    public static function catalogPurchaseStock(array $product, array $pickupStock, string $fulfillment = 'auto'): int
    {
        $deliveryStock = $product['delivery'] ? max(0, $product['stock'] - $product['reserved']) : 0;
        return match ($fulfillment) {
            'auto' => max($deliveryStock, ...array_values($pickupStock ?: [0])),
            'web' => $deliveryStock,
            default => $pickupStock[$fulfillment] ?? 0,
        };
    }

    public function catalogVariants(int $shopId, int $familyId): array
    {
        return $this->visibleCatalogProducts(['p.shop_id=?', 'f.id=?'], [$shopId, $familyId], limit: null);
    }

    private function visibleCatalogProducts(array $where, array $args, string $sort = '', ?int $limit = 100): array
    {
        array_unshift($where, "p.status='active'", "s.status='active'");
        $order = match ($sort) {
            'price-asc' => 'p.price, p.id DESC',
            'price-desc' => 'p.price DESC, p.id DESC',
            default => 'p.id DESC',
        };
        $rows = $limit !== null ? " LIMIT $limit" : '';
        return $this->rows('SELECT ' . $this->catalogProductFields() . $this->catalogProductSource()
            . " WHERE " . implode(' AND ', $where) . " ORDER BY $order$rows", $args);
    }

    private function catalogProductFields(): string
    {
        return "p.*,s.name AS shop_name,sr.title AS storefront_title,sl.slug AS storefront_slug,
            media.id AS cover_media_id,media.alt AS cover_media_alt,r.color,r.size,r.delivery,r.pickup,r.member_price,r.category_id,c.name AS category_name,
            f.id AS family_id, f.name AS family_name ";
    }

    private function catalogProductSource(): string
    {
        return " FROM products p JOIN shops s ON s.id=p.shop_id
            JOIN product_releases r ON r.id=p.release_id LEFT JOIN product_categories c ON c.id=r.category_id
            LEFT JOIN product_families f ON f.id=r.family_id
            LEFT JOIN storefront_live sl ON sl.shop_id=p.shop_id LEFT JOIN storefront_revisions sr ON sr.id=sl.revision_id
            LEFT JOIN product_release_media cover ON cover.release_id=r.id AND cover.position=1
            LEFT JOIN storefront_media media ON media.id=cover.media_id AND media.shop_id=p.shop_id AND media.withdrawn_at IS NULL";
    }
}
