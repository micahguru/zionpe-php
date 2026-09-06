<?php

declare(strict_types=1);

namespace ZionPe;

/**
 * ZionPe Billing for PHP: customers, plans, subscriptions, invoices, quotes,
 * hosted links, webhook endpoints, events. One secret key sent as a bearer
 * token over TLS. Money is always in the main unit (19.00). Every write
 * sends an Idempotency-Key, so a retried call never creates a second object.
 *
 *   $billing = new \ZionPe\Billing(getenv('ZIONPE_BILLING_KEY'));
 *   $customer = $billing->customers()->create(['email' => 'ada@example.com', 'name' => 'Ada']);
 *   $sub = $billing->subscriptions()->create(['customer' => $customer['id'], 'plan' => 'zp_plan_…']);
 *   $event = \ZionPe\Billing::constructWebhookEvent($rawBody, $_SERVER['HTTP_X_ZIONPE_SIGNATURE'] ?? null, $secret);
 */
final class Billing
{
    public const VERSION = '1.1.0';

    private string $apiKey;
    private string $baseUrl;
    private int $timeout;

    public function __construct(string $apiKey, string $baseUrl = 'https://zionpe.com/api/v1/billing', int $timeout = 30)
    {
        if (!preg_match('/^zionpe_(live|test)_sk_/', $apiKey)) {
            throw new ZionPeException('apiKey must be a ZionPe Billing secret key (zionpe_live_sk_… or zionpe_test_sk_…)', 'config');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
    }

    /** 'test' for zionpe_test_sk_… keys, otherwise 'live'. */
    public function mode(): string
    {
        return str_starts_with($this->apiKey, 'zionpe_test_') ? 'test' : 'live';
    }

    /** GET /me: which key is this. Throws on an invalid key. */
    public function me(): array
    {
        return $this->request('GET', '/me');
    }

    public function customers(): BillingResource { return new BillingResource($this, '/customers', ['update' => true, 'delete' => true]); }
    public function plans(): BillingResource { return new BillingResource($this, '/plans', ['update' => true, 'delete' => true]); }
    public function subscriptions(): BillingResource { return new BillingResource($this, '/subscriptions', ['actions' => ['cancel', 'pause', 'resume', 'change-plan', 'simulate-renewal']]); }
    public function invoices(): BillingResource { return new BillingResource($this, '/invoices', ['actions' => ['finalize', 'send', 'void', 'record-payment']]); }
    public function quotes(): BillingResource { return new BillingResource($this, '/quotes', ['actions' => ['send']]); }
    public function creditNotes(): BillingResource { return new BillingResource($this, '/credit-notes', ['readOnly' => true]); }
    public function transactions(): BillingResource { return new BillingResource($this, '/transactions', ['readOnly' => true]); }
    public function events(): BillingResource { return new BillingResource($this, '/events', ['readOnly' => true]); }
    public function checkoutSessions(): BillingResource { return new BillingResource($this, '/checkout/sessions'); }
    public function webhookEndpoints(): BillingResource { return new BillingResource($this, '/webhook-endpoints', ['update' => true, 'delete' => true, 'actions' => ['roll-secret']]); }

    /** Verify an incoming Billing webhook: the same t=,v1= scheme as Payments webhooks. */
    public static function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, string $secret, int $tolerance = 300): bool
    {
        return ZionPe::verifyWebhookSignature($rawBody, $signatureHeader, $secret, $tolerance);
    }

    /** Verify and decode. Throws ZionPeException on a bad signature. */
    public static function constructWebhookEvent(string $rawBody, ?string $signatureHeader, string $secret, int $tolerance = 300): array
    {
        return ZionPe::constructWebhookEvent($rawBody, $signatureHeader, $secret, $tolerance);
    }

    /** @internal */
    public function request(string $method, string $path, ?array $body = null, ?array $query = null, ?string $idempotencyKey = null): array
    {
        $isWrite = $method !== 'GET';
        $url = $this->baseUrl . $path;
        if ($query) {
            $q = http_build_query(array_filter($query, static fn ($v) => $v !== null));
            if ($q !== '') $url .= '?' . $q;
        }
        $bodyString = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES);
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'User-Agent: zionpe-php/' . self::VERSION, 'Accept: application/json'];
        if ($bodyString !== null) $headers[] = 'Content-Type: application/json';
        if ($isWrite) $headers[] = 'Idempotency-Key: ' . ($idempotencyKey ?? bin2hex(random_bytes(16)));

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);
        if ($bodyString !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyString);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new ZionPeException('Could not reach ZionPe: ' . $err, 'network', 0);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) $data = ['error' => ['type' => 'api_error', 'code' => 'invalid_json', 'message' => (string) $raw]];
        if ($status >= 300 || isset($data['error'])) {
            $e = $data['error'] ?? [];
            throw new ZionPeException($e['message'] ?? ('HTTP ' . $status), $e['code'] ?? ($e['type'] ?? ('http_' . $status)), $status, $data);
        }
        return $data;
    }
}

/** One resource of the Billing API. Reads: list / retrieve. Writes: create / update / delete / actions. */
final class BillingResource
{
    private Billing $client;
    private string $path;
    private array $caps;

    public function __construct(Billing $client, string $path, array $caps = [])
    {
        $this->client = $client;
        $this->path = $path;
        $this->caps = $caps;
    }

    public function list(array $params = []): array { return $this->client->request('GET', $this->path, null, $params); }
    public function retrieve(string $id): array { return $this->client->request('GET', $this->path . '/' . rawurlencode($id)); }

    public function create(array $params, ?string $idempotencyKey = null): array
    {
        $this->writable();
        return $this->client->request('POST', $this->path, $params, null, $idempotencyKey);
    }

    public function update(string $id, array $params, ?string $idempotencyKey = null): array
    {
        if (empty($this->caps['update'])) throw new ZionPeException('This resource cannot be updated', 'invalid_argument');
        return $this->client->request('PATCH', $this->path . '/' . rawurlencode($id), $params, null, $idempotencyKey);
    }

    /** Archive (customers, plans) or delete (webhook endpoints). */
    public function delete(string $id, ?string $idempotencyKey = null): array
    {
        if (empty($this->caps['delete'])) throw new ZionPeException('This resource cannot be deleted', 'invalid_argument');
        return $this->client->request('DELETE', $this->path . '/' . rawurlencode($id), null, null, $idempotencyKey);
    }

    /** POST {path}/{id}/{action}: cancel, pause, resume, change-plan, finalize, send, void, record-payment, roll-secret, simulate-renewal. */
    public function action(string $id, string $action, array $params = [], ?string $idempotencyKey = null): array
    {
        if (!in_array($action, $this->caps['actions'] ?? [], true)) throw new ZionPeException("Unknown action '{$action}' for {$this->path}", 'invalid_argument');
        return $this->client->request('POST', $this->path . '/' . rawurlencode($id) . '/' . $action, $params, null, $idempotencyKey);
    }

    private function writable(): void
    {
        if (!empty($this->caps['readOnly'])) throw new ZionPeException('This resource is read-only', 'invalid_argument');
    }
}
