<?php

declare(strict_types=1);

final class InvalidPaymentSignature extends RuntimeException {}
final class PaymentChannelUnavailable extends RuntimeException {}

final class PaymentChannels
{
    public function __construct(private readonly array $channels = [], public readonly ?string $checkoutProvider = null)
    {
        foreach ($channels as $provider => $channel) {
            if (!is_string($provider) || !self::validProvider($provider)
                || in_array($provider, ['demo', 'sandbox', 'promotion', 'internal'], true)
                || !is_array($channel) || !(($channel['checkout'] ?? null) instanceof Closure)
                || !(($channel['verify'] ?? null) instanceof Closure)
                || (isset($channel['capture_lookup']) && !$channel['capture_lookup'] instanceof Closure)
                || (isset($channel['refund_submit']) && !$channel['refund_submit'] instanceof Closure)
                || (isset($channel['refund_lookup']) && !$channel['refund_lookup'] instanceof Closure)) {
                throw new RuntimeException('Invalid payment channel registration.');
            }
        }
        if ($checkoutProvider !== null && !$this->supports($checkoutProvider)) {
            throw new RuntimeException('The configured checkout channel is not registered.');
        }
    }

    public static function fromEnvironment(): self
    {
        $file = getenv('COMMERCE_PAYMENT_EXTENSION');
        $channels = [];
        if ($file !== false && $file !== '') {
            if (!is_file($file) || !is_readable($file)) {
                throw new RuntimeException('Cannot read the configured payment extension.');
            }
            $channels = require $file;
            if (!is_array($channels)) {
                throw new RuntimeException('Payment extension must return channel definitions.');
            }
        }
        $provider = getenv('COMMERCE_CHECKOUT_CHANNEL');
        return new self($channels, $provider === false || $provider === '' ? null : $provider);
    }

    public static function validProvider(string $provider): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $provider) === 1;
    }

    public function supports(string $provider): bool
    {
        return isset($this->channels[$provider]);
    }

    public function checkout(string $provider, array $intent): string
    {
        if (!$this->supports($provider)) {
            throw new RuleViolation('原支付渠道暂不可用，请稍后重试。');
        }
        $url = $this->channels[$provider]['checkout']($intent);
        if (!is_string($url) || preg_match('/[\x00-\x20\x7F\\\\]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null) {
            throw new RuntimeException('Payment channel must return a valid HTTPS checkout URL.');
        }
        return $url;
    }

    public function verifiedEvent(string $provider, string $body, array $headers): ?array
    {
        if (!$this->supports($provider)) {
            throw new RuleViolation('支付渠道未注册。');
        }
        return $this->channels[$provider]['verify']($body, $headers);
    }

    public function canLookupCapture(string $provider): bool
    {
        return isset($this->channels[$provider]['capture_lookup']);
    }

    public function lookupCapture(string $provider, array $intent): ?array
    {
        if (!$this->canLookupCapture($provider)) {
            throw new RuleViolation('该渠道尚未配置查单，请等待支付回执。');
        }
        // The adapter authenticates results using the original checkout channel.
        $event = $this->channels[$provider]['capture_lookup']($intent);
        if ($event !== null && !is_array($event)) {
            throw new UnexpectedValueException('Invalid capture lookup response.');
        }
        return $event;
    }

    public function canSubmitReturn(string $provider): bool
    {
        return isset($this->channels[$provider]['refund_submit']);
    }

    public function canLookupReturn(string $provider): bool
    {
        return isset($this->channels[$provider]['refund_lookup']);
    }

    public function returnOperation(string $provider, array $intent, bool $submit): ?array
    {
        $key = $submit ? 'refund_submit' : 'refund_lookup';
        $adapter = $this->channels[$provider][$key] ?? null;
        if (!$adapter instanceof Closure) {
            throw new RuleViolation('原支付渠道尚未配置该退款操作。');
        }
        $event = $adapter($intent);
        if ($event !== null && !is_array($event)) {
            throw new UnexpectedValueException('Invalid refund operation response.');
        }
        return $event;
    }

    public function lookupExchange(string $provider, array $intent): ?array
    {
        $lookup = $this->channels[$provider]['exchange_lookup'] ?? null;
        if (!$lookup instanceof Closure) { throw new RuleViolation('该渠道尚未配置差价查单，请等待签名回执。'); }
        // The adapter authenticates the lookup response using its provider's credentials.
        $event = $lookup($intent);
        if ($event !== null && !is_array($event)) { throw new UnexpectedValueException('Invalid exchange lookup response.'); }
        return $event;
    }
}
