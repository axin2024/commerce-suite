<?php

declare(strict_types=1);

trait PaymentChannelOperations
{
    public function paymentCheckoutUrl(int $buyer, int $order): string
    {
        $this->actor($buyer, 'buyer');
        $row = $this->one("SELECT payment_provider,payment_token,total,UNIX_TIMESTAMP(expires_at) AS expires_at
            FROM orders WHERE id=? AND buyer_id=? AND status='unpaid' AND expires_at>UTC_TIMESTAMP()", [$order, $buyer]);
        if (($row['payment_provider'] ?? null) === null || (int) $row['total'] < 1) {
            throw new RuleViolation('订单当前无法发起渠道支付。');
        }
        return $this->paymentChannels->checkout($row['payment_provider'], $this->paymentIntent($row));
    }

    private function paymentIntent(array $order): array
    {
        return [
            'payment_token' => $order['payment_token'], 'amount' => (int) $order['total'], 'currency' => 'CNY',
            'expires_at' => (int) $order['expires_at'],
        ];
    }

    public function startBuyerPayment(int $buyer, int $order): string
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $order): string {
            $row = $this->one("SELECT payment_provider,payment_token,total,UNIX_TIMESTAMP(expires_at) AS expires_at
                FROM orders WHERE id=? AND buyer_id=? AND status='unpaid' AND expires_at>UTC_TIMESTAMP() FOR UPDATE",
                [$order, $buyer]);
            if (($row['payment_provider'] ?? null) === null || (int) $row['total'] < 1) {
                throw new RuleViolation('订单当前无法发起渠道支付。');
            }
            if ($this->one('SELECT order_id FROM buyer_payment_attempts WHERE order_id=?', [$order])) {
                throw new RuleViolation('该订单已有支付记录，请查看原收银台状态。');
            }
            $intent = $this->paymentIntent($row) + ['return_path' => '/?page=cashier&order=' . $order];
            $url = $this->paymentChannels->checkout($row['payment_provider'], $intent);
            $this->query('INSERT INTO buyer_payment_attempts (order_id,provider) VALUES (?,?)', [$order, $row['payment_provider']]);
            return $url;
        });
    }

    public function buyerCashier(int $buyer, int $order): ?array
    {
        $this->actor($buyer, 'buyer');
        $row = $this->one("SELECT o.id,o.status,o.total,o.payment_provider,RIGHT(o.payment_token,8) AS intent_suffix,
            o.expires_at,o.expires_at<=UTC_TIMESTAMP() AS expired,a.started_at,a.failure_reference,a.failed_at,
            " . self::ORDER_CLOSURE_COLUMNS . ",
            p.reference,p.created_at AS confirmed_at,
            (SELECT r.status FROM payment_receipts r WHERE r.order_id=o.id AND r.failure_code='late_capture'
                ORDER BY (r.status='refund_required') DESC,r.id DESC LIMIT 1) AS late_capture
            FROM orders o LEFT JOIN buyer_payment_attempts a ON a.order_id=o.id
            LEFT JOIN payments p ON p.order_id=o.id " . self::ORDER_CLOSURE_JOIN . ' WHERE o.id=? AND o.buyer_id=?', [$order, $buyer]);
        if (!$row) {
            return null;
        }
        $state = match (true) {
            $row['status'] === 'paid' => 'paid',
            $row['late_capture'] === 'refund_required' => 'late_capture',
            $row['late_capture'] === 'refunded' => 'refunded',
            $row['started_at'] !== null && $row['failed_at'] === null => 'confirming',
            $row['status'] === 'cancelled' || (bool) $row['expired'] => 'closed',
            $row['failed_at'] !== null => 'failed',
            default => 'pending',
        };
        $row['can_lookup'] = $state === 'confirming' && $row['payment_provider'] !== null
            && $this->paymentChannels->canLookupCapture($row['payment_provider']);
        $row['shops'] = $state === 'paid' ? $this->rows('SELECT s.name,m.id,m.total,m.fulfillment_channel
            FROM merchant_orders m JOIN shops s ON s.id=m.shop_id WHERE m.order_id=? ORDER BY m.id', [$order]) : [];
        return $row + ['state' => $state];
    }

    public function lookupBuyerPayment(int $buyer, int $order): void
    {
        $this->actor($buyer, 'buyer');
        $intent = $this->one("SELECT o.payment_provider,o.payment_token,o.total,UNIX_TIMESTAMP(o.expires_at) AS expires_at
            FROM orders o JOIN buyer_payment_attempts a ON a.order_id=o.id
            WHERE o.id=? AND o.buyer_id=? AND o.status<>'paid' AND a.failed_at IS NULL", [$order, $buyer]);
        if (!$intent) {
            throw new RuleViolation('当前没有待确认的支付意图。');
        }
        $provider = $intent['payment_provider'];
        $event = $this->paymentChannels->lookupCapture($provider, $this->paymentIntent($intent));
        if ($event === null) {
            return;
        }
        if (!in_array($event['type'] ?? null, ['capture', 'payment_failed'], true)
            || ($event['token'] ?? null) !== $intent['payment_token']) {
            throw new UnexpectedValueException('Capture lookup returned another intent.');
        }
        $this->applyPaymentChannelEvent($provider, $event);
    }

    public function receivePaymentChannelEvent(string $provider, string $body, array $headers): array
    {
        $event = $this->paymentChannels->verifiedEvent($provider, $body, $headers);
        if ($event === null) {
            return ['status' => 'ignored'];
        }
        return $this->applyPaymentChannelEvent($provider, $event);
    }

    private function applyPaymentChannelEvent(string $provider, array $event): array
    {
        $type = $event['type'] ?? null;
        $token = $event['token'] ?? '';
        $reference = $event['reference'] ?? null;
        $original = $event['payment_reference'] ?? '';
        $currency = $event['currency'] ?? null;
        $amount = $event['amount'] ?? null;
        if (!is_string($type) || !is_string($token) || !is_string($reference) || !is_string($original)
            || !is_string($currency) || !is_int($amount)) {
            throw new UnexpectedValueException('Invalid payment event fields.');
        }
        $digest = hash('sha256', json_encode([$type, $token, $reference, $original, $currency, $amount], JSON_THROW_ON_ERROR));
        return match ($type) {
            'exchange_capture','exchange_refund' => $this->confirmExchangeTransfer($provider,$type,$token,$original,$reference,$currency,$amount),
            'capture' => self::validSandboxFields($token, $reference, $currency, $amount) && $original === ''
                ? $this->recordCapture($provider, $token, $reference, $currency, $amount, $digest)
                : throw new UnexpectedValueException('Invalid capture fields.'),
            'payment_failed' => self::validSandboxFields($token, $reference, $currency, $amount) && $original === ''
                ? $this->recordBuyerPaymentFailure($provider, $token, $reference, $currency, $amount)
                : throw new UnexpectedValueException('Invalid payment failure fields.'),
            'return_refund' => self::validReturnReceipt($token, $reference, $original, $currency, $amount)
                ? $this->confirmReturnReceipt($provider, $token, $reference, $original, $currency, $amount, $digest)
                : throw new UnexpectedValueException('Invalid return refund fields.'),
            'return_refund_processing', 'return_refund_failed' => $amount > 0
                && self::validReturnReceipt($token, $reference, $original, $currency, $amount)
                ? $this->recordReturnChannelStatus($provider, $token, $reference, $original, $amount,
                    $type === 'return_refund_failed' ? 'failed' : 'processing')
                : throw new UnexpectedValueException('Invalid interim return refund fields.'),
            'exception_refund' => $token === '' && self::validPaymentReference($original)
                && self::validCaptureDetails($reference, $currency, $amount)
                ? $this->confirmExceptionRefund($provider, $reference, $original, $currency, $amount, $digest)
                : throw new UnexpectedValueException('Invalid exception refund fields.'),
            default => throw new UnexpectedValueException('Unknown event type.'),
        };
    }

    private function recordBuyerPaymentFailure(string $provider, string $token, string $reference, string $currency, int $amount): array
    {
        try {
            return $this->transaction(function () use ($provider, $token, $reference, $currency, $amount): array {
                $order = $this->one('SELECT id,status,payment_provider,total FROM orders WHERE payment_token=? FOR UPDATE', [$token]);
                if (!$order || $order['payment_provider'] !== $provider || $currency !== 'CNY' || (int) $order['total'] !== $amount) {
                    throw new RuleViolation('支付失败回执与原支付意图不符。');
                }
                $id = (int) $order['id'];
                $attempt = $this->one('SELECT failure_reference FROM buyer_payment_attempts WHERE order_id=? FOR UPDATE', [$id]);
                if (!$attempt) {
                    throw new RuleViolation('未找到对应的买家支付记录。');
                }
                if ($attempt['failure_reference'] !== null) {
                    if ($attempt['failure_reference'] !== $reference) {
                        throw new RuleViolation('支付失败流水已经登记。');
                    }
                    return ['status' => 'failed'];
                }
                if ($order['status'] === 'paid') {
                    return ['status' => 'ignored'];
                }
                $this->query('UPDATE buyer_payment_attempts SET failure_reference=?,failed_at=UTC_TIMESTAMP() WHERE order_id=?', [$reference, $id]);
                $this->audit(null, 'payment.failed', $id, ['provider' => $provider, 'reference' => $reference]);
                return ['status' => 'failed'];
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('该支付失败流水已用于其他支付意图。');
            }
            throw $error;
        }
    }

    private function rememberExternalRefund(string $provider, string $reference, string $digest): void
    {
        $this->query('INSERT INTO external_refund_receipts (provider,reference,event_sha256)
            VALUES (?,?,?) ON DUPLICATE KEY UPDATE event_sha256=event_sha256', [$provider, $reference, $digest]);
        $row = $this->one('SELECT event_sha256 FROM external_refund_receipts WHERE provider=? AND reference=? FOR UPDATE',
            [$provider, $reference]);
        if (!hash_equals($row['event_sha256'], $digest)) {
            throw new RuleViolation('该渠道退款流水对应的内容已存在。');
        }
    }

    private function confirmExceptionRefund(
        string $provider, string $reference, string $original, string $currency, int $amount, string $digest,
    ): array {
        return $this->transaction(function () use ($provider, $reference, $original, $currency, $amount, $digest): array {
            $this->rememberExternalRefund($provider, $reference, $digest);
            $receipt = $this->one('SELECT id,status,amount,currency,refund_reference FROM payment_receipts
                WHERE provider=? AND reference=? FOR UPDATE', [$provider, $original]);
            if (!$receipt || $receipt['currency'] !== $currency || (int) $receipt['amount'] !== $amount
                || ($receipt['status'] !== 'refund_required'
                    && ($receipt['status'] !== 'refunded' || $receipt['refund_reference'] !== $reference))) {
                throw new RuleViolation('未找到匹配的待退回实收流水。');
            }
            $id = (int) $receipt['id'];
            if ($receipt['status'] === 'refund_required') {
                $this->query("UPDATE payment_receipts SET status='refunded',refund_reference=?,resolved_at=UTC_TIMESTAMP()
                    WHERE id=?", [$reference, $id]);
                $this->audit(null, 'payment.exception_refunded', $id, ['provider' => $provider, 'reference' => $reference]);
            }
            return ['receipt_id' => $id, 'status' => 'refunded'];
        });
    }
}
