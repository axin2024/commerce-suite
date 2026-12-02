<?php

declare(strict_types=1);

trait ReturnPaymentOperations
{
    private const RETURN_TIMED_OUT = "COALESCE(a.last_submit_at,a.result_at,r.inspected_at,r.decided_at)
        <= UTC_TIMESTAMP()-INTERVAL 10 MINUTE";

    public function submitReturnPayment(int $finance, int $refund): void
    {
        $this->actor($finance, 'finance');
        $this->useReturnChannel($finance, $refund, null, true);
    }

    public function lookupReturnPayment(int $actor, int $refund): void
    {
        $profile = $this->actor($actor, 'buyer', 'finance');
        $this->useReturnChannel($actor, $refund, $profile['role'] === 'buyer' ? $actor : null, false);
    }

    private function useReturnChannel(int $actor, int $refund, ?int $buyer, bool $submit): void
    {
        $attempt = $this->transaction(function () use ($actor, $refund, $buyer, $submit): array {
            if ($submit) {
                // Serialize new monetary reservations with confirmations across all shops in the original order.
                $order = $this->one("SELECT o.id FROM refunds r JOIN order_items i ON i.id=r.item_id
                    JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN orders o ON o.id=m.order_id
                    WHERE r.id=? FOR UPDATE OF o", [$refund]);
            }
            $row = $this->one("SELECT r.status,r.refund_token,r.amount,p.provider,p.reference,p.amount AS paid,
                " . self::RETURN_TIMED_OUT . " AS timed_out,a.last_submit_at,a.last_lookup_at,a.submit_count,a.result,
                a.lookup_completed_at>=a.last_submit_at AS looked_up,
                a.last_submit_at>UTC_TIMESTAMP()-INTERVAL 30 SECOND AS recent_submit,
                a.last_lookup_at>UTC_TIMESTAMP()-INTERVAL 15 SECOND AS recent_lookup
                FROM refunds r JOIN order_items i ON i.id=r.item_id JOIN merchant_orders m ON m.id=i.merchant_order_id
                JOIN payments p ON p.order_id=m.order_id LEFT JOIN return_payment_attempts a ON a.refund_id=r.id
                WHERE r.id=? AND (? IS NULL OR r.buyer_id=?) FOR UPDATE OF r", [$refund, $buyer, $buyer]);
            if (!$row || $row['status'] !== 'refund_pending' || $row['refund_token'] === null
                || (int) $row['amount'] < 1 || (int) $row['amount'] > (int) $row['paid']) {
                throw new RuleViolation('当前没有可处理的渠道退款。');
            }
            if ($submit ? !$this->paymentChannels->canSubmitReturn($row['provider']) : !$this->paymentChannels->canLookupReturn($row['provider'])) {
                throw new RuleViolation('原支付渠道尚未配置该退款操作。');
            }
            if ($submit && ($row['recent_submit'] || ($row['last_submit_at'] !== null && $row['result'] !== 'failed'
                && (!$row['timed_out'] || !$row['looked_up'])))) {
                throw new RuleViolation('原退款已发起，请先查询渠道结果。');
            }
            if (!$submit && $row['recent_lookup']) {
                throw new RuleViolation('刚刚查询过渠道，请稍后刷新。');
            }
            if ($submit) {
                $otherRefunds = $this->rows("SELECT r.amount FROM refunds r JOIN order_items i ON i.id=r.item_id
                    JOIN merchant_orders m ON m.id=i.merchant_order_id
                    WHERE m.order_id=? AND r.id<>? AND (r.status='refunded'
                        OR (r.status='refund_pending' AND EXISTS (
                            SELECT 1 FROM return_payment_attempts a WHERE a.refund_id=r.id AND a.submit_count>0
                        ))) FOR SHARE OF r", [$order['id'], $refund]);
                if ((int) $row['amount'] > (int) $row['paid'] - array_sum(array_column($otherRefunds, 'amount'))) {
                    throw new RuleViolation('退款金额超过原支付剩余可退金额，请人工核对。');
                }
                $this->query('INSERT INTO return_payment_attempts (refund_id,submitted_at,last_submit_at,submit_count)
                    VALUES (?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE
                    submitted_at=COALESCE(submitted_at,UTC_TIMESTAMP()),last_submit_at=UTC_TIMESTAMP(),
                    submit_count=submit_count+1,lookup_completed_at=NULL,result=NULL,result_at=NULL,result_reference=NULL', [$refund]);
            } else {
                $this->query('INSERT INTO return_payment_attempts (refund_id,last_lookup_at) VALUES (?,UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE last_lookup_at=UTC_TIMESTAMP()', [$refund]);
            }
            $this->audit($actor, $submit ? 'refund.submitted_to_channel' : 'refund.channel_queried', $refund, [
                'provider' => $row['provider'], 'amount' => (int) $row['amount'],
            ]);
            return $row + ['lookup' => $submit ? null
                : $this->one('SELECT last_lookup_at FROM return_payment_attempts WHERE refund_id=?', [$refund])['last_lookup_at']];
        });
        try {
            $event = $this->paymentChannels->returnOperation($attempt['provider'], [
                'refund_token' => $attempt['refund_token'], 'payment_reference' => $attempt['reference'],
                'amount' => (int) $attempt['amount'], 'currency' => 'CNY',
            ], $submit);
        } catch (PaymentChannelUnavailable) {
            throw new RuleViolation('渠道暂未返回结果，请保留原申请并稍后查单。');
        }
        if ($event !== null) {
            if (!in_array($event['type'] ?? null, ['return_refund', 'return_refund_processing', 'return_refund_failed'], true)
                || ($event['token'] ?? null) !== $attempt['refund_token']) {
                throw new UnexpectedValueException('Refund channel returned another intent.');
            }
            $this->applyPaymentChannelEvent($attempt['provider'], $event);
        }
        if (!$submit) {
            $this->query('UPDATE return_payment_attempts SET lookup_completed_at=last_lookup_at
                WHERE refund_id=? AND submit_count=? AND last_lookup_at=?', [$refund, (int) $attempt['submit_count'], $attempt['lookup']]);
        }
    }

    private function recordReturnChannelStatus(
        string $provider, string $token, string $reference, string $payment, int $amount, string $status,
    ): array {
        return $this->transaction(function () use ($provider, $token, $reference, $payment, $amount, $status): array {
            $refund = $this->one('SELECT r.id,r.status,r.amount,p.provider,p.reference
                FROM refunds r JOIN order_items i ON i.id=r.item_id JOIN merchant_orders m ON m.id=i.merchant_order_id
                JOIN payments p ON p.order_id=m.order_id WHERE r.refund_token=? FOR UPDATE OF r', [$token]);
            if (!$refund || $refund['provider'] !== $provider || $refund['reference'] !== $payment
                || (int) $refund['amount'] !== $amount || !in_array($refund['status'], ['refund_pending', 'refunded'], true)) {
                throw new RuleViolation('退款渠道状态与原申请不符。');
            }
            $id = (int) $refund['id'];
            if ($refund['status'] === 'refunded') {
                return ['refund_id' => $id, 'status' => 'refunded'];
            }
            $prior = $this->one('SELECT result,result_reference FROM return_payment_attempts WHERE refund_id=? FOR UPDATE', [$id]);
            if ($prior && ($prior['result'] === 'failed' && $status === 'processing'
                || $prior['result'] === $status && $prior['result_reference'] === $reference)) {
                return ['refund_id' => $id, 'status' => $prior['result']];
            }
            $this->query('INSERT INTO return_payment_attempts (refund_id,result,result_reference,result_at)
                VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE result=?,result_reference=?,result_at=UTC_TIMESTAMP()',
                [$id, $status, $reference, $status, $reference]);
            $this->audit(null, 'refund.channel_status', $id, ['provider' => $provider, 'result' => $status, 'reference' => $reference]);
            return ['refund_id' => $id, 'status' => $status];
        });
    }

    public function financeReturnActions(int $finance, array $refund): array
    {
        $this->actor($finance, 'finance');
        $provider = $refund['payment_provider'];
        if ($provider === null || $refund['status'] !== 'refund_pending' || (int) $refund['amount'] === 0) {
            return ['submit' => false, 'lookup' => false];
        }
        $attempt = $this->one("SELECT a.result,a.last_submit_at,a.lookup_completed_at>=a.last_submit_at AS looked_up,
            a.last_submit_at>UTC_TIMESTAMP()-INTERVAL 30 SECOND AS recent_submit,
            " . self::RETURN_TIMED_OUT . ' AS timed_out
            FROM refunds r LEFT JOIN return_payment_attempts a ON a.refund_id=r.id WHERE r.id=?', [$refund['id']]);
        return [
            'lookup' => $this->paymentChannels->canLookupReturn($provider),
            'submit' => $this->paymentChannels->canSubmitReturn($provider) && !$attempt['recent_submit']
                && ($attempt['last_submit_at'] === null || $attempt['result'] === 'failed' || ($attempt['looked_up'] && $attempt['timed_out'])),
        ];
    }
}
