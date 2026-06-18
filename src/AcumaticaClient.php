<?php

declare(strict_types=1);

namespace Megzo\Acumatica;

use Megzo\Acumatica\Contracts\ErpConnector;
use Megzo\Acumatica\Exceptions\AcumaticaException;

/**
 * Minimal, dependency-free client for the Acumatica ERP (XRP) contract-based REST API.
 *
 * Auth: OAuth 2.0 Resource Owner Password Credentials (ROPC) — the right fit for
 * unattended server-to-server sync. The client obtains a Bearer access token from
 * {base}/identity/connect/token using the client_id/secret + service login, caches
 * it (with its refresh token) on disk, and refreshes it transparently on expiry or
 * a 401.
 *
 * Data: every request targets {base}/entity/{endpoint}/{version}/{Entity} — the
 * contract-based endpoint configured in Acumatica.
 *
 * Pure PHP (cURL + json) — no framework dependency, so it drops into any app.
 *
 * Config keys: base_url, endpoint_name, version, client_id, client_secret,
 *              username, password, scope, token_cache_path, timeout, verify_ssl
 *
 * @example
 *   $acu = new AcumaticaClient([
 *       'base_url'      => 'https://your.acumatica.com',
 *       'endpoint_name' => 'Default',
 *       'version'       => '24.200.001',
 *       'client_id'     => '....@Company',
 *       'client_secret' => '....',
 *       'username'      => 'admin',
 *       'password'      => '....',
 *   ]);
 *   $acu->upsertStockItem(['InventoryID' => 'GIFT-001', 'Descr' => 'Mug', 'ItemClass' => 'STOCKITEM']);
 */
class AcumaticaClient implements ErpConnector
{
    private array $config;

    /** @var array{access_token:string,refresh_token:?string,expires_at:int}|null */
    private ?array $token = null;

    public function __construct(array $config)
    {
        foreach (['base_url', 'endpoint_name', 'version', 'client_id', 'client_secret', 'username', 'password'] as $required) {
            if (empty($config[$required])) {
                throw new AcumaticaException("AcumaticaClient: missing required config key '{$required}'.");
            }
        }

        $config['base_url']           = rtrim((string) $config['base_url'], '/');
        $config['scope']            ??= 'api offline_access';
        $config['timeout']          ??= 30;
        $config['verify_ssl']       ??= true;
        $config['token_cache_path'] ??= sys_get_temp_dir() . '/megzo_acumatica_token.json';

        $this->config = $config;
    }

    /* ---------------------------------------------------------------------
     * Entity helpers
     * ------------------------------------------------------------------- */

    /** Create or update a Stock Item (keyed by InventoryID). Accepts a flat map or a pre-wrapped payload. */
    public function upsertStockItem(array $fields): array
    {
        return $this->put('StockItem', $this->autoWrap($fields));
    }

    /** Create a Sales Order. Pass a flat map (Details as a list of line maps) or a pre-wrapped payload. */
    public function createSalesOrder(array $fields): array
    {
        return $this->put('SalesOrder', $this->autoWrap($fields));
    }

    /** Create or update a Customer (keyed by CustomerID). */
    public function upsertCustomer(array $fields): array
    {
        return $this->put('Customer', $this->autoWrap($fields));
    }

    /** Find a SalesOrder by the external CustomerOrderNbr (for idempotency). Returns the raw record or null. */
    public function findSalesOrder(string $customerOrderNbr): ?array
    {
        $escaped = str_replace("'", "''", $customerOrderNbr);
        $res     = $this->get('SalesOrder', ['$filter' => "CustomerOrderNbr eq '{$escaped}'", '$top' => 1]);

        return $res[0] ?? null;
    }

    /** Retrieve stock items modified since the given time (unix ts / ISO-8601 / strtotime). */
    public function getStockItemsModifiedSince(string $since, array $expand = ['SalesPrices', 'WarehouseDetails']): array
    {
        $iso = $this->toAcumaticaDateTime($since);

        return $this->get('StockItem', [
            '$filter' => "LastModifiedDateTime gt datetimeoffset'{$iso}'",
            '$expand' => implode(',', $expand),
        ]);
    }

    /** Lightweight connectivity check: confirm OAuth works, then try a tiny endpoint read. */
    public function testConnection(): array
    {
        try {
            $this->getAccessToken();
        } catch (AcumaticaException $e) {
            return ['ok' => false, 'message' => 'OAuth failed: ' . $e->getMessage()];
        }

        try {
            $this->request('GET', 'StockItem', ['$top' => 1]);

            return ['ok' => true, 'message' => 'Connected — OAuth + endpoint reachable.'];
        } catch (AcumaticaException $e) {
            return ['ok' => true, 'warning' => true, 'message' => 'OAuth OK, but GET StockItem failed: ' . $e->getMessage()];
        }
    }

    /* ---------------------------------------------------------------------
     * Generic verbs against the contract endpoint
     * ------------------------------------------------------------------- */

    public function get(string $entity, array $query = []): array
    {
        return $this->request('GET', $entity, $query)['body'];
    }

    public function put(string $entity, array $payload, array $query = []): array
    {
        return $this->request('PUT', $entity, $query, $payload)['body'];
    }

    public function delete(string $entity, array $query = []): array
    {
        return $this->request('DELETE', $entity, $query)['body'];
    }

    /**
     * Low-level request. Adds the Bearer token, JSON-encodes the body, decodes the
     * response, and refreshes the token once on a 401 before giving up.
     *
     * @return array{status:int, body:array}
     */
    public function request(string $method, string $entity, array $query = [], ?array $body = null, bool $retryOnAuthFail = true): array
    {
        $url = $this->config['base_url'] . '/entity/' . $this->config['endpoint_name'] . '/' . $this->config['version'] . '/' . ltrim($entity, '/');
        if ($query) {
            $url .= '?' . http_build_query($query);
        }

        $headers = [
            'Authorization: Bearer ' . $this->getAccessToken(),
            'Accept: application/json',
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload   = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        // Transient-failure retry, but ONLY for idempotent reads. A PUT/POST is never
        // auto-retried here: if it actually reached the server we must not risk a duplicate —
        // the caller's findSalesOrder() dedup handles a safe re-run instead.
        $isIdempotent = $method === 'GET';
        $maxTransient = $isIdempotent ? 2 : 0;

        for ($attempt = 0; ; $attempt++) {
            try {
                [$status, $responseBody] = $this->http($method, $url, $headers, $payload);
            } catch (AcumaticaException $e) {
                if ($isIdempotent && $attempt < $maxTransient) {
                    usleep(200000 * (1 << $attempt)); // 200ms, 400ms
                    continue;
                }
                throw $e;
            }

            if ($isIdempotent && $attempt < $maxTransient && in_array($status, [429, 502, 503, 504], true)) {
                usleep(200000 * (1 << $attempt));
                continue;
            }
            break;
        }

        if ($status === 401 && $retryOnAuthFail) {
            $this->token = null;
            $this->forgetCachedToken();

            return $this->request($method, $entity, $query, $body, false);
        }

        $decoded = $responseBody === '' ? [] : json_decode($responseBody, true);
        if ($status < 200 || $status >= 300) {
            // Acumatica puts the real reason (field/validation/business/inner error) in the
            // response body, not the status line. Fold it into the message so what you log
            // is diagnosable instead of an opaque "failed with HTTP 422".
            $reason  = AcumaticaException::summarize($responseBody);
            $message = "Acumatica {$method} {$entity} failed with HTTP {$status}."
                . ($reason !== '' ? ' ' . $reason : '');
            throw new AcumaticaException($message, $status, $responseBody);
        }

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : []];
    }

    /* ---------------------------------------------------------------------
     * OAuth 2.0 (ROPC) token lifecycle
     * ------------------------------------------------------------------- */

    public function getAccessToken(): string
    {
        $token = $this->token ??= $this->loadCachedToken();

        if ($token && $token['expires_at'] > time() + 60) {
            return $token['access_token'];
        }

        if ($token && !empty($token['refresh_token'])) {
            try {
                return $this->storeToken($this->requestToken([
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $token['refresh_token'],
                ]))['access_token'];
            } catch (AcumaticaException) {
                // refresh token expired/revoked — fall through to a password grant
            }
        }

        return $this->storeToken($this->requestToken([
            'grant_type' => 'password',
            'username'   => $this->config['username'],
            'password'   => $this->config['password'],
            'scope'      => $this->config['scope'],
        ]))['access_token'];
    }

    /** @return array{access_token:string,refresh_token:?string,expires_at:int} */
    private function requestToken(array $extraParams): array
    {
        $params = array_merge([
            'client_id'     => $this->config['client_id'],
            'client_secret' => $this->config['client_secret'],
        ], $extraParams);

        [$status, $body] = $this->http(
            'POST',
            $this->config['base_url'] . '/identity/connect/token',
            ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query($params),
        );

        $data = json_decode($body, true);
        if ($status !== 200 || !isset($data['access_token'])) {
            $reason = AcumaticaException::summarize($body);
            throw new AcumaticaException(
                "Acumatica token request ({$extraParams['grant_type']}) failed with HTTP {$status}." . ($reason !== '' ? ' ' . $reason : ''),
                $status,
                $body,
            );
        }

        return [
            'access_token'  => (string) $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? ($extraParams['refresh_token'] ?? null),
            'expires_at'    => time() + (int) ($data['expires_in'] ?? 3600),
        ];
    }

    /* ---------------------------------------------------------------------
     * Token cache (best-effort file cache; degrades to in-memory)
     * ------------------------------------------------------------------- */

    private function loadCachedToken(): ?array
    {
        $path = $this->config['token_cache_path'];
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) && isset($data['access_token'], $data['expires_at']) ? $data : null;
    }

    private function storeToken(array $token): array
    {
        $this->token = $token;
        $path        = $this->config['token_cache_path'];

        if (!is_dir(\dirname($path))) {
            @mkdir(\dirname($path), 0750, true);
        }
        if (@file_put_contents($path, json_encode($token), LOCK_EX) !== false) {
            @chmod($path, 0600);
        }

        return $token;
    }

    private function forgetCachedToken(): void
    {
        $path = $this->config['token_cache_path'];
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /* ---------------------------------------------------------------------
     * Payload helpers (Acumatica wraps every field as {"value": x})
     * ------------------------------------------------------------------- */

    /**
     * Convert a flat associative array into Acumatica's {"field":{"value":x}} shape.
     * Already-wrapped values (['value'=>..]), detail-line lists, and the special
     * 'custom' block pass through untouched, so callers can mix flat and raw fields.
     */
    public function autoWrap(array $fields): array
    {
        $wrapped = [];
        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                if (array_key_exists('value', $value) || $key === 'custom') {
                    $wrapped[$key] = $value;
                } elseif (array_is_list($value)) {
                    $wrapped[$key] = array_map(
                        fn ($row) => is_array($row) ? $this->autoWrap($row) : ['value' => $row],
                        $value,
                    );
                } else {
                    $wrapped[$key] = $this->autoWrap($value);
                }
                continue;
            }
            $wrapped[$key] = ['value' => $value];
        }

        return $wrapped;
    }

    /** Flatten an Acumatica record ({"f":{"value":x}}) back to a plain map. */
    public static function unwrap(array $record): array
    {
        $flat = [];
        foreach ($record as $key => $value) {
            if (is_array($value) && array_key_exists('value', $value)) {
                $flat[$key] = $value['value'];
            } elseif (is_array($value) && array_is_list($value)) {
                $flat[$key] = array_map(fn ($row) => is_array($row) ? self::unwrap($row) : $row, $value);
            } else {
                $flat[$key] = $value;
            }
        }

        return $flat;
    }

    private function toAcumaticaDateTime(string $since): string
    {
        $ts = ctype_digit($since) ? (int) $since : strtotime($since);
        if ($ts === false) {
            throw new AcumaticaException("Unparseable datetime: {$since}");
        }

        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /**
     * Single cURL transport point.
     *
     * @return array{0:int,1:string} [httpStatus, responseBody]
     */
    private function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => (int) $this->config['timeout'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => (bool) $this->config['verify_ssl'],
            CURLOPT_SSL_VERIFYHOST => $this->config['verify_ssl'] ? 2 : 0,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new AcumaticaException("cURL transport error calling {$url}: {$err}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, (string) $response];
    }
}
