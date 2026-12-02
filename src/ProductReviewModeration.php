<?php

declare(strict_types=1);

trait ProductReviewModeration
{
    public function reportProductReview(int $reporter, int $review, ?int $image, string $reason): int
    {
        $this->actor($reporter, 'buyer', 'merchant');
        return $this->transaction(function () use ($reporter, $review, $image, $reason): int {
            $row = $this->lockedReview($review);
            $target = $image ?? 0;
            $prior = $this->one('SELECT id FROM product_review_reports WHERE review_id=? AND target_key=? AND reporter_id=? FOR UPDATE',
                [$review, $target, $reporter]);
            if ($prior) {
                return (int) $prior['id'];
            }
            if ($row['state'] !== 'public' || ($image !== null && $this->reviewImageState($review, $image) !== 'public')) {
                throw new RuleViolation('这项内容已不公开。');
            }
            $report = $this->insert('INSERT INTO product_review_reports (review_id,image_id,reporter_id,content_version,reason)
                VALUES (?,?,?,?,?)', [$review, $image, $reporter, $row['content_version'], self::reviewText($reason, 400)]);
            $this->audit($reporter, 'review.reported', $review, ['report_id' => $report, 'image_id' => $image]);
            return $report;
        });
    }

    private function lockedReview(int $review): array
    {
        $row = $this->one('SELECT id,state,content_version,buyer_id FROM product_reviews WHERE id=? FOR UPDATE', [$review]);
        if (!$row) {
            throw new RuleViolation('评价不存在。');
        }
        return $row;
    }

    private function reviewImageState(int $review, int $image): string
    {
        $row = $this->one('SELECT state FROM product_review_images WHERE review_id=? AND id=? FOR UPDATE', [$review, $image]);
        if (!$row) {
            throw new RuleViolation('图片不属于这条评价。');
        }
        return $row['state'];
    }

    public function reviewModerationQueue(int $admin, int $before, bool $all = false): array
    {
        $this->actor($admin, 'admin');
        return $this->rows('SELECT r.id,r.state,r.created_at,p.name,s.name AS shop,
            EXISTS(SELECT 1 FROM product_review_images f WHERE f.review_id=r.id AND f.state=\'pending\') AS pending_images,
            EXISTS(SELECT 1 FROM product_review_reports q WHERE q.review_id=r.id AND q.decision_id IS NULL) AS open_reports,
            EXISTS(SELECT 1 FROM product_review_decisions d JOIN product_review_appeals a ON a.decision_id=d.id
                WHERE d.review_id=r.id AND a.resolution IS NULL) AS open_appeals
            FROM product_reviews r JOIN products p ON p.id=r.product_id JOIN shops s ON s.id=r.shop_id
            WHERE (?=0 OR r.id<?)' . ($all ? '' : ' HAVING pending_images OR open_reports OR open_appeals') . '
            ORDER BY r.id DESC LIMIT 21', [$before, $before]);
    }

    public function reviewModerationCase(int $admin, int $review): ?array
    {
        $this->actor($admin, 'admin');
        $row = $this->one('SELECT r.*,p.name,s.name AS shop FROM product_reviews r JOIN products p ON p.id=r.product_id
            JOIN shops s ON s.id=r.shop_id WHERE r.id=?', [$review]);
        if (!$row) {
            return null;
        }
        $row['images'] = $this->reviewImages([$review], false)[$review] ?? [];
        $row['reports'] = $this->rows('SELECT id,image_id,reporter_id,content_version,reason,decision_id,created_at
            FROM product_review_reports WHERE review_id=? ORDER BY id DESC', [$review]);
        $row['decisions'] = $this->rows('SELECT d.*,a.body AS appeal_body,a.resolution,a.response,a.resolved_at,a.resolved_by
            FROM product_review_decisions d LEFT JOIN product_review_appeals a ON a.decision_id=d.id
            WHERE d.review_id=? ORDER BY d.id DESC', [$review]);
        return $row;
    }

    public function moderateProductReview(int $admin, int $review, ?int $image, int $expected, string $state, string $reason): int
    {
        $this->actor($admin, 'admin');
        $reason = self::reviewText($reason, 400);
        return $this->transaction(function () use ($admin, $review, $image, $expected, $state, $reason): int {
            $row = $this->lockedReview($review);
            self::assertReviewVersion($row, $expected);
            return $this->recordReviewDecision($admin, $row, $image, $state, $reason);
        });
    }

    private static function assertReviewVersion(array $row, int $expected): void
    {
        if ((int) $row['content_version'] !== $expected) {
            throw new RuleViolation('处置记录已更新，请刷新后再操作。');
        }
    }

    private function recordReviewDecision(int $admin, array $review, ?int $image, string $state, string $reason): int
    {
        $id = (int) $review['id'];
        $old = $image === null ? $review['state'] : $this->reviewImageState($id, $image);
        if (!in_array($state, ['public', 'hidden'], true)) {
            throw new RuleViolation('请选择有效的处置结果。');
        }
        if ($old === $state && !$this->one('SELECT id FROM product_review_reports
            WHERE review_id=? AND target_key=? AND decision_id IS NULL LIMIT 1 FOR UPDATE', [$id, $image ?? 0])) {
            throw new RuleViolation('内容已是所选状态，且没有对应的待处理举报。');
        }
        $version = (int) $review['content_version'] + 1;
        $this->query('UPDATE product_reviews SET state=?,content_version=? WHERE id=?',
            [$image === null ? $state : $review['state'], $version, $id]);
        if ($image !== null) {
            $this->query('UPDATE product_review_images SET state=? WHERE review_id=? AND id=?', [$state, $id, $image]);
        }
        $decision = $this->insert('INSERT INTO product_review_decisions (review_id,image_id,reviewer_id,content_version,old_state,new_state,reason)
            VALUES (?,?,?,?,?,?,?)', [$id, $image, $admin, $version, $old, $state, $reason]);
        $this->query('UPDATE product_review_reports SET decision_id=? WHERE review_id=? AND target_key=? AND decision_id IS NULL',
            [$decision, $id, $image ?? 0]);
        $this->audit($admin, 'review.moderated', $id, ['decision_id' => $decision, 'image_id' => $image,
            'content_version' => $version, 'from' => $old, 'to' => $state, 'reason' => $reason]);
        return $decision;
    }

    public function buyerReviewNotices(int $buyer, int $before): array
    {
        $this->actor($buyer, 'buyer');
        return $this->rows('SELECT d.id,d.image_id,d.new_state,d.reason,d.created_at,r.order_item_id,p.name,a.resolution,a.resolved_at
            FROM product_reviews r JOIN product_review_decisions d ON d.review_id=r.id JOIN products p ON p.id=r.product_id
            LEFT JOIN product_review_appeals a ON a.decision_id=d.id
            WHERE r.buyer_id=? AND (?=0 OR d.id<?) ORDER BY d.id DESC LIMIT 21', [$buyer, $before, $before]);
    }

    public function appealProductReview(int $buyer, int $item, int $decision, string $body): void
    {
        $this->actor($buyer, 'buyer');
        $this->transaction(function () use ($buyer, $item, $decision, $body): void {
            $row = $this->one("SELECT d.review_id FROM product_review_decisions d JOIN product_reviews r ON r.id=d.review_id
                WHERE d.id=? AND r.buyer_id=? AND r.order_item_id=? AND d.new_state='hidden'", [$decision, $buyer, $item]);
            if (!$row) {
                throw new RuleViolation('只有评价作者可以申诉这项隐藏决定。');
            }
            $this->lockedReview((int) $row['review_id']);
            if ($this->one('SELECT decision_id FROM product_review_appeals WHERE decision_id=? FOR UPDATE', [$decision])) {
                return;
            }
            $this->query('INSERT INTO product_review_appeals (decision_id,buyer_id,body) VALUES (?,?,?)',
                [$decision, $buyer, self::reviewText($body, 400)]);
            $this->audit($buyer, 'review.appealed', (int) $row['review_id'], ['decision_id' => $decision]);
        });
    }

    public function resolveProductReviewAppeal(int $admin, int $review, int $decision, int $expected, string $resolution, string $response): void
    {
        $this->actor($admin, 'admin');
        if (!in_array($resolution, ['upheld', 'restored'], true)) {
            throw new RuleViolation('请选择申诉结果。');
        }
        $response = self::reviewText($response, 400);
        $this->transaction(function () use ($admin, $review, $decision, $expected, $resolution, $response): void {
            $row = $this->lockedReview($review);
            self::assertReviewVersion($row, $expected);
            $appeal = $this->one('SELECT d.image_id,a.resolution FROM product_review_decisions d JOIN product_review_appeals a ON a.decision_id=d.id
                WHERE d.id=? AND d.review_id=? FOR UPDATE', [$decision, $review]);
            if (!$appeal || $appeal['resolution'] !== null) {
                throw new RuleViolation('该申诉已处理或不属于这条评价。');
            }
            $latest = $this->one('SELECT id FROM product_review_decisions WHERE review_id=? AND image_id <=> ?
                ORDER BY content_version DESC LIMIT 1 FOR UPDATE', [$review, $appeal['image_id']]);
            if ((int) $latest['id'] !== $decision) {
                $resolution = 'superseded';
            } elseif ($resolution === 'restored') {
                $image = $appeal['image_id'] === null ? null : (int) $appeal['image_id'];
                $this->recordReviewDecision($admin, $row, $image, 'public', $response);
            }
            $this->query('UPDATE product_review_appeals SET resolution=?,response=?,resolved_by=?,resolved_at=UTC_TIMESTAMP()
                WHERE decision_id=?', [$resolution, $response, $admin, $decision]);
            $this->audit($admin, 'review.appeal_decided', $review, ['decision_id' => $decision, 'resolution' => $resolution]);
        });
    }
}
