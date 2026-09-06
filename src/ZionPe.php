<?php

declare(strict_types=1);

namespace ZionPe;

/**
 * ZionPe Payments for PHP.
 *
 * Signs every request with your Site Secret (HMAC-SHA256 of "{timestamp}.{body}")
 * and verifies the X-ZionPe-Signature on incoming webhooks.
 * https://docs.zionpe.com/api-reference/authentication
 */
final class ZionPe
{
    public const VERSION = '1.1.0';

    private string $siteKey;
    private string $siteSecret;
    private string $baseUrl;
    private int $timeout;

    public function __construct(string $siteKey, string $siteSecret, string $baseUrl = 'https://zionpe.com/api', int $timeout = 30)
    {
        if ($siteKey === '' || $siteSecret === '') {
            throw new ZionPeException('siteKey and siteSecret are required', 'config');
        }
        $this->siteKey = $siteKey;
        $this->siteSecret = $siteSecret;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
    }

    /** 'sandbox' for zionpe_sandbox_… keys, otherwise 'live'. */
    public function mode(): string
    {
        return preg_match('/^zionpe_(sandbox|test)_/', $this->siteKey) ? 'sandbox' : 'live';
    }

    /** Signed headers for a body string. */
    public function sign(string $body = ''): array
    {
        $ts = (string) time();
        return [
            'X-ZionPe-Timestamp: ' . $ts,
            'X-ZionPe-Signature: ' . hash_hmac('sha256', $ts . '.' . $body, $this->siteSecret),
        ];
    }

    /**
     * Create a hosted checkout session. Amounts in the main unit (29.99).
     * @param array $params line_items|amount, currency, success_url, cancel_url, metadata, customer_email, expires_in_minutes…
     */
    public function createCheckoutSession(array $params, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey ? ['Idempotency-Key: ' . $idempotencyKey] : [];
        return $this->request('POST', '/checkout/sessions', ['site_key' => $this->siteKey] + $params, $headers);
    }

    /** Signed read: includes metadata and payment_intent_id. */
    public function retrieveCheckoutSession(string $sessionId): array
    {
        if (!preg_match('/^cs_[a-f0-9]{32}$/', $sessionId)) {
            throw new ZionPeException('Invalid session id', 'invalid_argument');
        }
        $data = $this->request('GET', '/checkout/sessions/' . $sessionId, null, ['X-ZionPe-Site-Key: ' . $this->siteKey]);
        return $data['session'];
    }

    /** Signed no-op. Throws when the signature does not verify. */
    public function ping(): array
    {
        $data = $this->request('POST', '/checkout/ping', ['site_key' => $this->siteKey]);
        if (empty($data['signed'])) {
            throw new ZionPeException($data['message'] ?? 'Signature did not verify', $data['code'] ?? 'signature_invalid', 200, $data);
        }
        return $data;
    }

    /** Refund. $amount in the main unit; null for a full refund. */
    public function createRefund(string $paymentIntentId, ?float $amount = null, ?string $reason = null): array
    {
        $body = ['siteKey' => $this->siteKey, 'paymentIntentId' => $paymentIntentId];
        if ($amount !== null) $body['amount'] = $amount;
        if ($reason !== null) $body['reason'] = $reason;
        return $this->request('POST', '/wp/checkout/refund', $body);
    }

    /**
     * Verify an incoming webhook. Pass the RAW body (file_get_contents('php://input')),
     * the X-ZionPe-Signature header and the endpoint's whsec_ secret.
     */
    public static function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || !$signatureHeader) return false;
        if (!preg_match('/(?:^|,)\s*t=(\d+)/', $signatureHeader, $tm)) return false;
        if (!preg_match_all('/(?:^|,)\s*v1=([a-f0-9]+)/', $signatureHeader, $sm)) return false;
        $t = (int) $tm[1];
        if (abs(time() - $t) > $tolerance) return false;
        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        foreach ($sm[1] as $sig) {
            if (hash_equals($expected, $sig)) return true;
        }
        return false;
    }

    /** Verify and decode. Throws ZionPeException on a bad signature. */
    public static function constructWebhookEvent(string $rawBody, ?string $signatureHeader, string $secret, int $tolerance = 300): array
    {
        if (!self::verifyWebhookSignature($rawBody, $signatureHeader, $secret, $tolerance)) {
            throw new ZionPeException('Webhook signature did not verify', 'signature_verification_failed', 400);
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new ZionPeException('Webhook body is not JSON', 'invalid_payload', 400);
        }
        return $event;
    }

    private function request(string $method, string $path, ?array $body, array $extraHeaders = []): array
    {
        $bodyString = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES);
        $headers = array_merge(
            $body === null ? [] : ['Content-Type: application/json'],
            $this->sign($bodyString),
            ['User-Agent: zionpe-php/' . self::VERSION],
            $extraHeaders
        );
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyString); // the same string that was signed
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new ZionPeException('Could not reach ZionPe: ' . $err, 'network', 0);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) $data = ['success' => false, 'message' => (string) $raw];
        if ($status >= 300 || ($data['success'] ?? false) === false) {
            throw new ZionPeException($data['message'] ?? ('HTTP ' . $status), $data['code'] ?? ('http_' . $status), $status, $data);
        }
        return $data;
    }
}

final class ZionPeException extends \RuntimeException
{
    public string $errorCode;
    public int $status;
    public ?array $body;

    public function __construct(string $message, string $errorCode = 'error', int $status = 0, ?array $body = null)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = $status;
        $this->body = $body;
    }
}
