<?php

declare(strict_types=1);

$checkoutUrl = getenv('COMMERCE_BRIDGE_CHECKOUT_URL');
$checkoutSecret = getenv('COMMERCE_BRIDGE_CHECKOUT_SECRET');
$webhookSecret = getenv('COMMERCE_BRIDGE_WEBHOOK_SECRET');
$refundUrl = getenv('COMMERCE_BRIDGE_REFUND_URL') ?: '';
if (!is_string($checkoutUrl) || !filter_var($checkoutUrl, FILTER_VALIDATE_URL)
    || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
    || parse_url($checkoutUrl, PHP_URL_QUERY) !== null || parse_url($checkoutUrl, PHP_URL_FRAGMENT) !== null
    || parse_url($checkoutUrl, PHP_URL_USER) !== null
    || !is_string($checkoutSecret) || strlen($checkoutSecret) < 32
    || !is_string($webhookSecret) || strlen($webhookSecret) < 32 || hash_equals($checkoutSecret, $webhookSecret)) {
    throw new RuntimeException('Configure a bridge checkout URL and two independent signing secrets.');
}

$channel = [
    'checkout' => static function (array $intent) use ($checkoutUrl, $checkoutSecret): string {
        $query = http_build_query($intent, '', '&', PHP_QUERY_RFC3986);
        return $checkoutUrl . '?' . $query . '&signature=' . hash_hmac('sha256', $query, $checkoutSecret);
    },
    'verify' => static function (string $body, array $headers) use ($webhookSecret): ?array {
        $timestamp = $headers['x-bridge-timestamp'] ?? '';
        $signature = $headers['x-bridge-signature'] ?? '';
        if (!preg_match('/^[0-9]{10}$/D', $timestamp) || abs(time() - (int) $timestamp) > 300
            || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $webhookSecret), $signature)) {
            throw new InvalidPaymentSignature();
        }
        $event = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($event) || array_is_list($event)) {
            throw new UnexpectedValueException('Expected a payment event object.');
        }
        return $event;
    },
];

if ($refundUrl !== '') {
    if (!filter_var($refundUrl, FILTER_VALIDATE_URL) || parse_url($refundUrl, PHP_URL_SCHEME) !== 'https'
        || parse_url($refundUrl, PHP_URL_USER) !== null || parse_url($refundUrl, PHP_URL_FRAGMENT) !== null) {
        throw new RuntimeException('Configure a valid HTTPS refund bridge URL.');
    }
    $verify = $channel['verify'];
    $send = static function (string $operation, array $intent) use ($refundUrl, $checkoutSecret, $verify): ?array {
        $body = json_encode(['operation' => $operation] + $intent, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $checkoutSecret);
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'content' => $body, 'timeout' => 8, 'follow_location' => 0, 'ignore_errors' => true,
            'header' => ["Content-Type: application/json", "X-Bridge-Timestamp: $timestamp", "X-Bridge-Signature: $signature"],
        ]]);
        $stream = @fopen($refundUrl, 'rb', false, $context);
        if ($stream === false) {
            throw new PaymentChannelUnavailable('Refund bridge unavailable.');
        }
        try {
            $reply = stream_get_contents($stream, 65_537);
            $meta = stream_get_meta_data($stream);
        } finally {
            fclose($stream);
        }
        $headers = $meta['wrapper_data'];
        if ($reply === false || strlen($reply) > 65_536 || $meta['timed_out'] || !preg_match('~^HTTP/\S+ (200|204)\b~', $headers[0] ?? '', $status)) {
            throw new PaymentChannelUnavailable('Refund bridge did not return a confirmation.');
        }
        if ($status[1] === '204') {
            return null;
        }
        $fields = [];
        foreach (array_slice($headers, 1) as $header) {
            $pair = explode(':', $header, 2);
            if (count($pair) === 2) {
                $fields[strtolower($pair[0])] = trim($pair[1]);
            }
        }
        return $verify($reply, $fields);
    };
    $channel['refund_submit'] = static fn(array $intent): ?array => $send('submit', $intent);
    $channel['refund_lookup'] = static fn(array $intent): ?array => $send('lookup', $intent);
}

return ['bridge_v1' => $channel];
