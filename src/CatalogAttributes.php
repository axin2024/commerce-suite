<?php

declare(strict_types=1);

final class CatalogAttributeViolation extends RuleViolation
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

trait CatalogAttributes
{
    private const LENGTH_UNITS = ['mm' => 1_000_000, 'cm' => 10_000_000, 'm' => 1_000_000_000];
    public const ATTRIBUTE_TYPES = ['text' => '文字', 'enum' => '单选枚举', 'length' => '长度', 'composition' => '成分比例'];

    public static function categoryTemplateExample(string $name): array
    {
        return match ($name) {
            '家纺' => [
                ['key' => 'length', 'label' => '长度', 'type' => 'length', 'unit' => 'cm', 'required' => true, 'search' => true, 'compare' => true],
                ['key' => 'width', 'label' => '宽度', 'type' => 'length', 'unit' => 'cm', 'required' => true, 'search' => true, 'compare' => true],
                ['key' => 'composition', 'label' => '成分比例', 'type' => 'composition', 'required' => true, 'compare' => true],
                ['key' => 'material', 'label' => '主要材质', 'type' => 'enum', 'options' => ['棉', '麻', '羊毛', '聚酯纤维', '混纺'], 'search' => true, 'compare' => true],
                ['key' => 'care', 'label' => '洗护说明', 'type' => 'text', 'required' => true, 'compare' => true],
            ],
            '服装' => [
                ['key' => 'fit', 'label' => '版型', 'type' => 'enum', 'options' => ['修身', '标准', '宽松'], 'required' => true, 'search' => true, 'compare' => true],
                ['key' => 'fit_size', 'label' => '尺码', 'type' => 'enum', 'options' => ['XS', 'S', 'M', 'L', 'XL', 'XXL'], 'required' => true, 'search' => true, 'compare' => true],
            ],
            default => [],
        };
    }

    public function activeCategoryTemplates(?int $category = null): array
    {
        $where = $category === null ? '' : ' AND t.category_id=?';
        $rows = $this->rows("SELECT t.* FROM category_attribute_templates t
            JOIN (SELECT category_id, MAX(version) AS version FROM category_attribute_templates GROUP BY category_id) latest
                ON latest.category_id=t.category_id AND latest.version=t.version WHERE 1=1$where",
            $category === null ? [] : [$category]);
        $templates = [];
        foreach ($rows as $row) {
            $templates[$row['category_id']] = $this->decodeTemplate($row);
        }
        return $templates;
    }

    private function decodeTemplate(array $row): array
    {
        $row['fields'] = json_decode($row['fields'], true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    private function lockedCategoryTemplate(int $category): ?array
    {
        $row = $this->one('SELECT * FROM category_attribute_templates WHERE category_id=? AND version IS NOT NULL
            ORDER BY version DESC LIMIT 1 FOR SHARE', [$category]);
        return $row === null ? null : $this->decodeTemplate($row);
    }

    public function saveCategoryTemplateDraft(int $admin, int $category, int $base, array $fields): int
    {
        $this->actor($admin, 'admin');
        if (count($fields) > 16) {
            throw new RuleViolation('每个类目最多维护 16 个属性。');
        }
        $definitions = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                throw new RuleViolation('类目属性格式无效。');
            }
            $key = self::attributeString($field['key'] ?? '');
            $label = self::attributeString($field['label'] ?? '');
            if ($key === '' && $label === '') {
                continue;
            }
            $type = self::attributeString($field['type'] ?? '');
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) || isset($definitions[$key]) || $label === ''
                || strlen($label) > 120 || !isset(self::ATTRIBUTE_TYPES[$type])) {
                throw new RuleViolation('请检查属性编号、名称及类型。属性编号须唯一并以小写字母开头。');
            }
            $unit = self::attributeString($field['unit'] ?? '');
            if ($type === 'length' && !isset(self::LENGTH_UNITS[$unit])) {
                throw new CatalogAttributeViolation($key, "「$label」的长度单位须为 mm、cm 或 m。");
            }
            $options = $field['options'] ?? [];
            if (is_string($options)) {
                $options = preg_split('/[\r\n,，]+/u', $options) ?: [];
            }
            $options = array_values(array_unique(array_filter(array_map(self::attributeString(...), (array) $options),
                static fn(string $value): bool => $value !== '')));
            if ($type === 'enum' && (!$options || count($options) > 24
                || array_filter($options, static fn(string $value): bool => strlen($value) > 100))) {
                throw new CatalogAttributeViolation($key, "请给「$label」填写 1 到 24 个有效的枚举选项。");
            }
            $definitions[$key] = [
                'key' => $key, 'label' => $label, 'type' => $type,
                'unit' => $type === 'length' ? $unit : '', 'options' => $type === 'enum' ? $options : [],
                'required' => !empty($field['required']), 'search' => !empty($field['search']), 'compare' => !empty($field['compare']),
            ];
        }
        return $this->transaction(function () use ($admin, $category, $base, $definitions): int {
            $this->lockAttributeCategory($category, true);
            $current = $this->lockedCategoryTemplate($category);
            if ($base !== (int) ($current['version'] ?? 0)) {
                throw new RuleViolation('类目模板已更新，请刷新后重新预览。');
            }
            return $this->insert('INSERT INTO category_attribute_templates (category_id,base_version,fields,created_by) VALUES (?,?,?,?)',
                [$category, $base, json_encode(array_values($definitions), JSON_THROW_ON_ERROR), $admin]);
        });
    }

    private function lockAttributeCategory(int $category, bool $exclusive = false): void
    {
        if (!$this->one('SELECT id FROM product_categories WHERE id=?' . ($exclusive ? ' FOR UPDATE' : ' FOR SHARE'), [$category])) {
            throw new RuleViolation('请选择有效的商品分类。');
        }
    }

    public function categoryTemplatePreview(int $admin, int $category, int $draft): array
    {
        $this->actor($admin, 'admin');
        $row = $this->one('SELECT * FROM category_attribute_templates WHERE id=? AND category_id=? AND version IS NULL', [$draft, $category]);
        if (!$row) {
            throw new RuleViolation('类目模板预览已失效。');
        }
        return $this->categoryTemplateImpact($this->decodeTemplate($row));
    }

    public function publishCategoryTemplate(int $admin, int $category, int $draft): int
    {
        $this->actor($admin, 'admin');
        return $this->transaction(function () use ($admin, $category, $draft): int {
            $this->lockAttributeCategory($category, true);
            $row = $this->one('SELECT * FROM category_attribute_templates WHERE category_id=? AND id=? FOR UPDATE', [$category, $draft]);
            if (!$row) {
                throw new RuleViolation('请先预览当前类目的模板。');
            }
            if ($row['version'] !== null) {
                return (int) $row['version'];
            }
            $version = (int) ($this->lockedCategoryTemplate($category)['version'] ?? 0);
            if ($version !== (int) $row['base_version']) {
                throw new RuleViolation('类目模板已更新，请根据当前版本重新预览。');
            }
            $version++;
            $impact = $this->categoryTemplateImpact($this->decodeTemplate($row));
            $this->query('UPDATE category_attribute_templates SET version=?,published_by=?,published_at=UTC_TIMESTAMP() WHERE id=?',
                [$version, $admin, $draft]);
            $this->audit($admin, 'catalog.template_published', $draft, [
                'category_id' => $category, 'version' => $version, 'affected' => $impact['affected'],
                'needs_attention' => count($impact['needs_attention']),
            ]);
            return $version;
        });
    }

    private function categoryTemplateImpact(array $template): array
    {
        $products = $this->rows("SELECT p.id,p.sku,p.name,a.series_defaults,a.sku_overrides
            FROM product_releases r JOIN products p ON p.release_id=r.id
            LEFT JOIN catalog_release_attributes a ON a.release_id=r.id
            WHERE r.category_id=? AND p.status='active' ORDER BY p.id", [$template['category_id']]);
        $open = [];
        foreach ($products as $product) {
            $values = array_replace($this->attributeObject($product['series_defaults']), $this->attributeObject($product['sku_overrides']));
            $problems = $this->attributeProblems($template['fields'], $values);
            if ($problems) {
                $open[] = ['id' => $product['id'], 'sku' => $product['sku'], 'name' => $product['name'], 'problems' => $problems];
            }
        }
        return ['template' => $template, 'affected' => count($products), 'needs_attention' => $open];
    }

    public function categoryTemplateStatus(int $admin, int $category): ?array
    {
        $this->actor($admin, 'admin');
        $template = $this->activeCategoryTemplates($category)[$category] ?? null;
        return $template ? $this->categoryTemplateImpact($template) : null;
    }

    private static function attributeString(mixed $value): string
    {
        return is_string($value) && preg_match('//u', $value) ? trim($value) : '';
    }

    private function attributeObject(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function isCompatibleAttribute(array $field, mixed $value): bool
    {
        return match ($field['type']) {
            'length' => is_int($value) && $value > 0 && $value % intdiv(self::LENGTH_UNITS[$field['unit']], 10_000) === 0
                && $value < self::LENGTH_UNITS[$field['unit']] * 1_000_000,
            'composition' => is_array($value) && $value && array_sum($value) === 10_000,
            'enum' => in_array($value, $field['options'], true),
            'text' => is_string($value) && $value !== '' && strlen($value) <= 600,
        };
    }

    private function attributeProblems(array $fields, array $values): array
    {
        $problems = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            if (!array_key_exists($key, $values)) {
                if ($field['required']) {
                    $problems[$key] = $field['label'] . '待补';
                }
            } elseif (!$this->isCompatibleAttribute($field, $values[$key])) {
                $problems[$key] = $field['label'] . '需确认（类型、单位精度或可选值已变更）';
            }
        }
        return $problems;
    }

    private function parseAttribute(array $field, mixed $raw): mixed
    {
        $value = self::attributeString($raw);
        if ($value === '' && is_string($raw) && trim($raw) === '') {
            return null;
        }
        if ($field['type'] === 'length' && preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,4}))?$/D', $value, $parts)) {
            $factor = self::LENGTH_UNITS[$field['unit']];
            $value = (int) $parts[1] * $factor + (int) str_pad($parts[2] ?? '', 4, '0') * intdiv($factor, 10_000);
        }
        if ($field['type'] === 'composition') {
            $composition = [];
            foreach (preg_split('/[,，\r\n]+/u', $value) ?: [] as $entry) {
                if (!preg_match('/^\s*([^:：%％]{1,40}?)\s*[:：]\s*([0-9]{1,3})(?:\.([0-9]{1,2}))?\s*[%％]?\s*$/uD', $entry, $parts)
                    || isset($composition[trim($parts[1])]) || trim($parts[1]) === '') {
                    throw new CatalogAttributeViolation($field['key'], '「' . $field['label'] . '」请按“棉:80, 麻:20”填写，每种成分填写一次。');
                }
                $percent = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
                if ($percent <= 0 || $percent > 10_000) {
                    throw new CatalogAttributeViolation($field['key'], '「' . $field['label'] . '」每项比例须大于 0% 且不超过 100%。');
                }
                $composition[trim($parts[1])] = $percent;
            }
            $value = $composition;
        }
        if (!$this->isCompatibleAttribute($field, $value)) {
            $reason = match ($field['type']) {
                'length' => '请填写大于零的长度，最多四位小数，单位为 ' . $field['unit'] . '。',
                'composition' => '各成分合计须为 100%。',
                'enum' => '请选择当前模板中的选项。',
                'text' => '请填写有效的文字。',
            };
            throw new CatalogAttributeViolation($field['key'], '「' . $field['label'] . '」' . $reason);
        }
        return $value;
    }

    private function seriesAttributeDefaults(int $family, int $category): ?array
    {
        return $this->one('SELECT f.release_id,a.series_defaults FROM catalog_series_attributes f
            JOIN catalog_release_attributes a ON a.release_id=f.release_id WHERE f.family_id=? AND f.category_id=? FOR SHARE',
            [$family, $category]);
    }

    private function saveReleaseAttributes(int $release, int $family, int $category, int $base, ?array $input, bool $draft = false, int $origin = 0): void
    {
        $template = $this->lockedCategoryTemplate($category);
        if (!$template) {
            return;
        }
        if (isset($input['template']) && filter_var($input['template'], FILTER_VALIDATE_INT) !== (int) $template['id']) {
            throw new RuleViolation('类目模板已更新，请核对当前属性后重新提交。');
        }
        foreach (['defaults', 'overrides', 'clear_defaults', 'clear_overrides'] as $part) {
            if (isset($input[$part]) && !is_array($input[$part])) {
                throw new RuleViolation('提交的商品属性格式无效。');
            }
        }
        $defaults = $this->seriesAttributeDefaults($family, $category);
        $series = $this->attributeObject($defaults['series_defaults'] ?? null);
        $original = $series;
        $source = $origin ?: $base;
        $previous = $source ? $this->one('SELECT a.sku_overrides,a.series_defaults,a.series_base,a.updates_defaults,r.state
            FROM catalog_release_attributes a
            JOIN product_releases r ON r.id=a.release_id WHERE a.release_id=? AND r.family_id=? AND r.category_id=? FOR SHARE',
            [$source, $family, $category]) : null;
        $overrides = $this->attributeObject($previous['sku_overrides'] ?? null);
        $previousDefaults = $this->attributeObject($previous['series_defaults'] ?? null);
        if ($previous && $origin) {
            $overrides = array_replace($previousDefaults, $overrides);
        } elseif (!empty($previous['updates_defaults']) && !in_array($previous['state'], ['approved', 'legacy'], true)) {
            $previousBase = $previous['series_base'] === null ? [] : $this->attributeObject($this->one(
                'SELECT series_defaults FROM catalog_release_attributes WHERE release_id=? FOR SHARE', [$previous['series_base']]
            )['series_defaults'] ?? null);
            foreach (array_unique(array_merge(array_keys($previousBase), array_keys($previousDefaults))) as $key) {
                if (($previousBase[$key] ?? null) === ($previousDefaults[$key] ?? null)) {
                    continue;
                }
                if (isset($previousDefaults[$key])) {
                    $series[$key] = $previousDefaults[$key];
                } else {
                    unset($series[$key]);
                }
            }
        }
        foreach ($template['fields'] as $field) {
            $key = $field['key'];
            if (array_key_exists($key, $input['defaults'] ?? [])) {
                $value = $this->parseAttribute($field, $input['defaults'][$key]);
                if ($value !== null) {
                    $series[$key] = $value;
                }
            }
            if (($input['clear_defaults'][$key] ?? '') === '1') {
                unset($series[$key]);
            }
            if (array_key_exists($key, $input['overrides'] ?? [])) {
                $value = $this->parseAttribute($field, $input['overrides'][$key]);
                if ($value !== null) {
                    $overrides[$key] = $value;
                } elseif (!isset($overrides[$key]) || $this->isCompatibleAttribute($field, $overrides[$key])) {
                    unset($overrides[$key]);
                }
            }
            if (($input['clear_overrides'][$key] ?? '') === '1') {
                unset($overrides[$key]);
            }
        }
        $keys = array_column($template['fields'], null, 'key');
        $series = array_intersect_key($series, $keys);
        $overrides = array_intersect_key($overrides, $keys);
        $effective = array_replace($series, $overrides);
        $problems = $this->attributeProblems($template['fields'], $effective);
        if ($problems && !$draft) {
            throw new CatalogAttributeViolation(array_key_first($problems), implode('；', $problems) . '。');
        }
        $this->query('INSERT INTO catalog_release_attributes
            (release_id,template_id,series_base,series_defaults,sku_overrides,updates_defaults) VALUES (?,?,?,?,?,?)',
            [$release, $template['id'], $defaults['release_id'] ?? null, json_encode((object) $series, JSON_THROW_ON_ERROR),
                json_encode((object) $overrides, JSON_THROW_ON_ERROR), (int) ($original != $series)]);
        foreach ($effective as $key => $value) {
            if ($keys[$key]['type'] !== 'composition' && $this->isCompatibleAttribute($keys[$key], $value)) {
                $this->query('INSERT INTO catalog_release_attribute_values (release_id,attribute_key,value_type,filter_value)
                    VALUES (?,?,?,?)', [$release, $key, $keys[$key]['type'], (string) $value]);
            }
        }
    }

    private function checkReleaseAttributes(int $release, array $proposal, bool $publish): void
    {
        if ($proposal['category_id'] === null) {
            return;
        }
        $category = (int) $proposal['category_id'];
        $family = (int) $proposal['family_id'];
        $this->lockAttributeCategory($category);
        $template = $this->lockedCategoryTemplate($category);
        $attributes = $this->one('SELECT * FROM catalog_release_attributes WHERE release_id=?', [$release]);
        if (($template['id'] ?? null) !== ($attributes['template_id'] ?? null)) {
            throw new RuleViolation('待审版本使用的类目模板已变化，请由商家按当前模板重新提交。');
        }
        if ($attributes === null) {
            return;
        }
        $latest = $this->seriesAttributeDefaults($family, $category);
        if (($latest['release_id'] ?? null) !== $attributes['series_base']) {
            throw new RuleViolation('审核期间系列默认值已更新，请由商家重新提交。');
        }
        $effective = array_replace($this->attributeObject($attributes['series_defaults']), $this->attributeObject($attributes['sku_overrides']));
        $problems = $this->attributeProblems($template['fields'], $effective);
        if ($problems) {
            throw new CatalogAttributeViolation(array_key_first($problems), implode('；', $problems) . '。');
        }
        if ($publish && $attributes['updates_defaults']) {
            $this->query('INSERT INTO catalog_series_attributes (family_id,category_id,release_id) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE release_id=?', [$family, $category, $release, $release]);
        }
    }

    private static function displayLength(int $value, string $unit): string
    {
        $factor = self::LENGTH_UNITS[$unit];
        $whole = intdiv($value, $factor);
        $fraction = intdiv($value % $factor, intdiv($factor, 10_000));
        return $fraction === 0 ? (string) $whole : $whole . '.' . rtrim(str_pad((string) $fraction, 4, '0', STR_PAD_LEFT), '0');
    }

    private function formatAttribute(array $field, mixed $value): string
    {
        return match ($field['type']) {
            'length' => self::displayLength($value, $field['unit']),
            'composition' => implode(', ', array_map(static fn($name, $rate): string =>
                $name . ':' . rtrim(rtrim(number_format($rate / 100, 2, '.', ''), '0'), '.') . '%',
                array_keys($value), array_values($value))),
            default => $value,
        };
    }

    private function savedReleaseAttributes(int $release): ?array
    {
        return $this->one('SELECT a.*,t.version,t.fields,t.category_id FROM catalog_release_attributes a
            JOIN category_attribute_templates t ON t.id=a.template_id WHERE a.release_id=?', [$release]);
    }

    public function catalogAttributeEditValues(int $release, array $template): array
    {
        $snapshot = $this->savedReleaseAttributes($release);
        $result = ['overrides' => [], 'defaults' => []];
        if (($snapshot['category_id'] ?? null) !== $template['category_id']) {
            return $result;
        }
        $result['defaults'] = $this->attributeObject($snapshot['series_defaults']);
        $overrides = $this->attributeObject($snapshot['sku_overrides']);
        foreach ($template['fields'] as $field) {
            $key = $field['key'];
            if ($result['defaults'] && isset($result['defaults'][$key]) && $this->isCompatibleAttribute($field, $result['defaults'][$key])) {
                $result['defaults'][$key] = $this->formatAttribute($field, $result['defaults'][$key]);
            } else {
                unset($result['defaults'][$key]);
            }
            if (isset($overrides[$key]) && $this->isCompatibleAttribute($field, $overrides[$key])) {
                $result['overrides'][$key] = $this->formatAttribute($field, $overrides[$key]);
            }
        }
        return $result;
    }

    public function catalogAttributeDetails(int $release, ?int $category = null, bool $historical = false): array
    {
        $snapshot = $this->savedReleaseAttributes($release);
        $current = !$historical && $category ? ($this->activeCategoryTemplates($category)[$category] ?? null) : null;
        $values = array_replace($this->attributeObject($snapshot['series_defaults'] ?? null), $this->attributeObject($snapshot['sku_overrides'] ?? null));
        $rows = [];
        foreach ($this->attributeObject($snapshot['fields'] ?? null) as $field) {
            $value = $values[$field['key']] ?? null;
            if ($value !== null && $this->isCompatibleAttribute($field, $value)) {
                $rows[$field['key']] = $field + ['value' => $this->formatAttribute($field, $value)];
            }
        }
        $pending = $this->attributeProblems($current['fields'] ?? [], $values);
        foreach ($current['fields'] ?? [] as $field) {
            if (isset($pending[$field['key']]) && !isset($rows[$field['key']])) {
                $rows[$field['key']] = $field + ['value' => null];
            }
        }
        return ['version' => $snapshot['version'] ?? null, 'fields' => $rows, 'pending' => $pending];
    }

    private function searchableCategoryFields(?int $category): array
    {
        if ($category === null) {
            return [];
        }
        $template = $this->activeCategoryTemplates($category)[$category] ?? null;
        return array_column(array_filter($template['fields'] ?? [], static fn(array $field): bool =>
            $field['search'] && $field['type'] !== 'composition'), null, 'key');
    }

    private function categoryFacetValue(array $field, mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        if ($field['type'] === 'length') {
            if (!preg_match('/^[1-9]\d{0,14}$/D', (string) $value)) {
                return null;
            }
            $value = (int) $value;
        } else {
            $value = (string) $value;
        }
        return $this->isCompatibleAttribute($field, $value) ? (string) $value : null;
    }

    public function catalogAttributeFilterInput(int $category, array $input): array
    {
        $result = [];
        foreach ($this->searchableCategoryFields($category) as $key => $field) {
            $value = self::attributeString($input[$key] ?? '');
            if ($value === '' || strlen($value) > 600 || !in_array($field['type'], ['length', 'text'], true)) {
                continue;
            }
            try {
                $result[$key] = (string) $this->parseAttribute($field, $value);
            } catch (CatalogAttributeViolation) {
                $result[$key] = '格式无效';
            }
        }
        return $result;
    }
}
