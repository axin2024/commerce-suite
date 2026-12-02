<?php

declare(strict_types=1);

trait ProductReviews
{
    public const REVIEW_PAGE_SIZE = 12;
    public const REVIEW_MAX_IMAGES = 3;
    public const REVIEW_IMAGE_BYTES = 2 * 1024 * 1024;

    private function reviewOrderLine(int $buyer, int $item, bool $lock): ?array
    {
        return $this->one('SELECT i.id,i.product_id,i.name,i.sku,i.quantity,m.shop_id,m.order_id,
            COALESCE(r.color,\'\') AS color,COALESCE(r.size,\'\') AS size,r.family_id,
            ' . self::DELIVERED_ORDER_ITEM_UNITS . ' AS received
            FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN orders o ON o.id=m.order_id
            LEFT JOIN product_releases r ON r.id=i.product_release_id
            WHERE i.id=? AND o.buyer_id=? AND o.status=\'paid\'' . ($lock ? ' FOR UPDATE OF i,m' : ''), [$item, $buyer]);
    }

    public function buyerReviewLine(int $buyer, int $item): ?array
    {
        $this->actor($buyer, 'buyer');
        $line = $this->reviewOrderLine($buyer, $item, false);
        if (!$line) {
            return null;
        }
        $review = $this->one('SELECT * FROM product_reviews WHERE order_item_id=? AND buyer_id=?', [$item, $buyer]);
        if ($review) {
            $review['images'] = $this->reviewImages([(int) $review['id']], false)[$review['id']] ?? [];
            $review['decisions'] = $this->rows('SELECT d.*,a.body AS appeal_body,a.resolution,a.response
                FROM product_review_decisions d LEFT JOIN product_review_appeals a ON a.decision_id=d.id
                WHERE d.review_id=? ORDER BY d.id DESC', [$review['id']]);
        }
        return $line + ['review' => $review];
    }

    public function submitProductReview(int $buyer, int $item, int $rating, string $body, array $images): int
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $item, $rating, $body, $images): int {
            $line = $this->reviewOrderLine($buyer, $item, true);
            if (!$line || (int) $line['received'] !== (int) $line['quantity']) {
                throw new RuleViolation('订单行全部收货或核销后，购买人可以评价。');
            }
            $existing = $this->one('SELECT id FROM product_reviews WHERE order_item_id=? FOR UPDATE', [$item]);
            if ($existing) {
                return (int) $existing['id'];
            }
            $body = self::reviewText($body, 1200);
            if ($rating < 1 || $rating > 5 || count($images) > self::REVIEW_MAX_IMAGES) {
                throw new RuleViolation('请选择 1–5 星，最多可上传三张晒单图片。');
            }
            $review = $this->insert('INSERT INTO product_reviews
                (order_item_id,buyer_id,shop_id,product_id,family_id,sku,color,size,rating,body) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$item, $buyer, $line['shop_id'], $line['product_id'], $line['family_id'], $line['sku'],
                    $line['color'], $line['size'], $rating, $body]);
            foreach (array_values($images) as $index => $image) {
                [$content, $width, $height] = self::encodeReviewImage($image);
                $this->query('INSERT INTO product_review_images (review_id,position,width,height,content) VALUES (?,?,?,?,?)',
                    [$review, $index + 1, $width, $height, $content]);
            }
            $this->audit($buyer, 'review.submitted', $review, ['order_item_id' => $item, 'images' => count($images)]);
            return $review;
        });
    }

    private static function reviewText(string $text, int $limit): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (!preg_match('/^.{1,' . $limit . '}$/usD', $text)
            || preg_match('/[\x00-\x08\x0b-\x1f\x7f-\x9f]/u', $text)) {
            throw new RuleViolation("请填写 1–$limit 字的有效内容。");
        }
        return $text;
    }

    private static function encodeReviewImage(string $content): array
    {
        $shape = strlen($content) <= self::REVIEW_IMAGE_BYTES ? @getimagesizefromstring($content) : false;
        if (!$shape || !in_array($shape['mime'], ['image/webp', 'image/jpeg', 'image/png'], true)
            || max($shape[0], $shape[1]) > 4096 || min($shape[0], $shape[1]) < 1) {
            throw new RuleViolation('请上传 2 MiB 内的 JPEG、PNG 或 WebP 图片，最长边不超过 4096 像素。');
        }
        if (!function_exists('imagewebp')) {
            throw new RuleViolation('晒单图片处理暂不可用，请稍后重试。');
        }
        $image = @imagecreatefromstring($content);
        if (!$image) {
            throw new RuleViolation('图片内容不完整，请更换文件。');
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagesavealpha($image, true);
        ob_start();
        try {
            $encoded = imagewebp($image, null, 82);
        } finally {
            $clean = ob_get_clean();
        }
        if (!$encoded || !$clean || strlen($clean) > self::REVIEW_IMAGE_BYTES) {
            throw new RuleViolation('图片无法保存，请尝试较小的图片。');
        }
        return [$clean, $shape[0], $shape[1]];
    }

    private function reviewImages(array $reviews, bool $public): array
    {
        if (!$reviews) {
            return [];
        }
        $result = [];
        $holders = implode(',', array_fill(0, count($reviews), '?'));
        foreach ($this->rows("SELECT id,review_id,position,state,width,height FROM product_review_images
            WHERE review_id IN ($holders)" . ($public ? " AND state='public'" : '') . ' ORDER BY review_id,position', $reviews) as $image) {
            $result[$image['review_id']][] = $image;
        }
        return $result;
    }

    private const REVIEW_CATALOG_VISIBLE = "EXISTS (SELECT 1 FROM products p JOIN product_releases rel ON rel.id=p.release_id
        JOIN shops s ON s.id=p.shop_id AND s.status='active'
        WHERE p.shop_id=r.shop_id AND p.status='active'
          AND ((r.family_id IS NOT NULL AND rel.family_id=r.family_id) OR (r.family_id IS NULL AND p.id=r.product_id)))";

    public function productReviewImage(int $image, int $viewer = 0): ?array
    {
        if ($viewer) {
            $user = $this->profile($viewer);
            return $this->one('SELECT f.content FROM product_review_images f JOIN product_reviews r ON r.id=f.review_id
                WHERE f.id=? AND (r.buyer_id=? OR ?=1)', [$image, $viewer, (int) (($user['role'] ?? '') === 'admin')]);
        }
        return $this->one("SELECT f.content FROM product_review_images f JOIN product_reviews r ON r.id=f.review_id
            WHERE f.id=? AND f.state='public' AND r.state='public' AND " . self::REVIEW_CATALOG_VISIBLE, [$image]);
    }

    private const HAS_REVIEW_IMAGE = "EXISTS (SELECT 1 FROM product_review_images f WHERE f.review_id=r.id AND f.state='public')";

    public static function reviewVariantKey(array $review): string
    {
        return hash('sha256', json_encode([$review['product_id'], $review['sku'], $review['color'], $review['size']], JSON_THROW_ON_ERROR));
    }

    public function publicProductReviews(array $product, string $variant, string $rating, bool $photos, int $before): array
    {
        return $this->transaction(function () use ($product, $variant, $rating, $photos, $before): array {
            $where = "r.state='public' AND r.shop_id=? AND ";
            $args = [$product['shop_id']];
            if ($product['family_id'] === null) {
                $where .= 'r.family_id IS NULL AND r.product_id=?';
                $args[] = $product['id'];
            } else {
                $where .= 'r.family_id=?';
                $args[] = $product['family_id'];
            }
            $distribution = array_fill(1, 5, 0);
            $photoCount = 0;
            foreach ($this->rows('SELECT r.rating,COUNT(*) AS total,SUM(' . self::HAS_REVIEW_IMAGE . ') AS photos
                FROM product_reviews r WHERE ' . $where . ' GROUP BY r.rating', $args) as $group) {
                $distribution[$group['rating']] = (int) $group['total'];
                $photoCount += (int) $group['photos'];
            }
            $variants = [];
            foreach ($this->rows('SELECT DISTINCT r.product_id,r.sku,r.color,r.size FROM product_reviews r WHERE '
                . $where . ' ORDER BY r.color,r.size,r.sku,r.product_id', $args) as $option) {
                $variants[self::reviewVariantKey($option)] = $option;
            }
            if ($variant !== '') {
                if (isset($variants[$variant])) {
                    $where .= ' AND r.product_id=? AND r.sku=? AND r.color=? AND r.size=?';
                    array_push($args, ...array_values($variants[$variant]));
                } else {
                    $where .= ' AND 1=0';
                }
            }
            if ($rating === 'low') {
                $where .= ' AND r.rating<=2';
            } elseif (in_array($rating, ['1', '2', '3', '4', '5'], true)) {
                $where .= ' AND r.rating=?';
                $args[] = (int) $rating;
            }
            if ($photos) {
                $where .= ' AND ' . self::HAS_REVIEW_IMAGE;
            }
            if ($before > 0) {
                $where .= ' AND r.id<?';
                $args[] = $before;
            }
            $limit = self::REVIEW_PAGE_SIZE + 1;
            $reviews = $this->rows('SELECT r.id,r.rating,r.body,r.sku,r.color,r.size,r.created_at,s.name AS shop_name,
                reply.body AS reply_body,reply.created_at AS reply_at
                FROM product_reviews r JOIN shops s ON s.id=r.shop_id
                LEFT JOIN LATERAL (SELECT body,created_at FROM product_review_replies WHERE review_id=r.id
                    ORDER BY version DESC LIMIT 1) reply ON TRUE
                WHERE ' . $where . ' ORDER BY r.id DESC LIMIT ' . $limit, $args);
            $next = null;
            if (count($reviews) === $limit) {
                array_pop($reviews);
                $next = (int) $reviews[array_key_last($reviews)]['id'];
            }
            $images = $this->reviewImages(array_column($reviews, 'id'), true);
            foreach ($reviews as &$review) {
                $review['images'] = $images[$review['id']] ?? [];
            }
            unset($review);
            return ['reviews' => $reviews, 'distribution' => $distribution, 'photos' => $photoCount,
                'variants' => $variants, 'next' => $next];
        });
    }

    public function merchantPublicReviews(int $merchant, int $before): array
    {
        $shop = $this->shopActor($merchant, 'support');
        return $this->rows("SELECT r.id,r.rating,r.body,r.sku,r.color,r.size,r.created_at,p.name,
            reply.body AS reply_body,COALESCE(reply.version,0) AS reply_version
            FROM product_reviews r JOIN products p ON p.id=r.product_id
            LEFT JOIN LATERAL (SELECT body,version FROM product_review_replies WHERE review_id=r.id
                ORDER BY version DESC LIMIT 1) reply ON TRUE
            WHERE r.shop_id=? AND r.state='public'" . ($before > 0 ? ' AND r.id<?' : '') . ' ORDER BY r.id DESC LIMIT 21',
            $before > 0 ? [$shop['shop_id'], $before] : [$shop['shop_id']]);
    }

    public function replyToProductReview(int $merchant, int $review, int $expected, string $body): int
    {
        $body = self::reviewText($body, 1200);
        return $this->transaction(function () use ($merchant, $review, $expected, $body): int {
            $shop = $this->shopActor($merchant, 'support');
            $row = $this->one("SELECT id FROM product_reviews WHERE id=? AND shop_id=? AND state='public' FOR UPDATE",
                [$review, $shop['shop_id']]);
            if (!$row) {
                throw new RuleViolation('该评价不可回复或不属于本店。');
            }
            $current = $this->one('SELECT version FROM product_review_replies WHERE review_id=? ORDER BY version DESC LIMIT 1 FOR UPDATE', [$review]);
            if ((int) ($current['version'] ?? 0) !== $expected) {
                throw new RuleViolation('店铺回复已更新，请刷新后重试。');
            }
            $version = $expected + 1;
            $this->query('INSERT INTO product_review_replies (review_id,version,merchant_id,body) VALUES (?,?,?,?)',
                [$review, $version, $merchant, $body]);
            $this->audit($merchant, 'review.replied', $review, ['reply_version' => $version]);
            return $version;
        });
    }
}
