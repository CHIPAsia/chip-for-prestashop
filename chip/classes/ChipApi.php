<?php
/**
 * CHIP for PrestaShop - CHIP Collect API client.
 *
 * PHP 8.1+ optimized. Singleton keyed by md5(secret_key . brand_id) so that
 * different credentials get different instances (see CHIP-API-SPEC.md).
 *
 * @author CHIPAsia
 * @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

class ChipApi
{
    public const API_BASE = 'https://gate.chip-in.asia/api/v1';

    protected string $secret_key;

    protected string $brand_id;

    protected int $timeout = 15;

    /** @var array<string, ChipApi> instances keyed by md5(secret_key . brand_id) */
    protected static array $instances = [];

    protected function __construct(string $secret_key, string $brand_id)
    {
        $this->secret_key = $secret_key;
        $this->brand_id = $brand_id;
    }

    /**
     * Singleton: different credentials => different instance.
     */
    public static function getInstance(string $secret_key, string $brand_id): self
    {
        $key = md5($secret_key . '|' . $brand_id);

        return self::$instances[$key] ??= new self($secret_key, $brand_id);
    }

    /**
     * Build the full API URL. Cache-bust `time` is always added on GET
     * requests (see CHIP-API-SPEC.md).
     *
     * @param string $path e.g. /purchases/
     * @param array  $params
     */
    protected function buildUrl(string $path, array $params = []): string
    {
        $url = self::API_BASE . '/' . ltrim($path, '/');
        if ($params !== []) {
            $url .= '?' . http_build_query($params);
        }

        return $url;
    }

    /**
     * Perform an HTTP request (GET/POST) with a JSON body.
     * Prefers cURL, falls back to a stream context.
     *
     * @param string $method GET or POST
     * @param string $path   API path
     * @param array  $body   JSON body
     * @param array  $query  query params (time cache-bust is added automatically)
     *
     * @return array|string|false decoded JSON response (array, raw string for
     *                            e.g. /public_key/), or false on failure
     */
    protected function request(string $method, string $path, array $body = [], array $query = []): array|string|false
    {
        if ($method === 'GET') {
            $query['time'] = time();
        }

        $url = $this->buildUrl($path, $query);
        $json = json_encode($body);
        $headers = [
            'Authorization: Bearer ' . $this->secret_key,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $response = false;
        $status = 0;

        if (function_exists('curl_init')) {
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, $url);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            if ($method === 'POST') {
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $json);
            }
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $json,
                    'timeout' => $this->timeout,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $response = @file_get_contents($url, false, $context);
            $response_headers = function_exists('http_get_last_response_headers')
                ? http_get_last_response_headers()
                : ($http_response_header ?? []);
            foreach ($response_headers as $header_line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header_line, $matches)) {
                    $status = (int) $matches[1];
                    break;
                }
            }
        }

        if ($response === false || $status < 200 || $status >= 300) {
            PrestaShopLogger::addLog('CHIP: API request failed for ' . $path . ' (status ' . $status . ')', 3, null, 'ChipApi', null, true);

            return false;
        }
        if ($response === '') {
            PrestaShopLogger::addLog('CHIP: API returned an empty response for ' . $path . ' (status ' . $status . ')', 3, null, 'ChipApi', null, true);

            return false;
        }

        $decoded = json_decode($response, true);
        if ($decoded === null) {
            PrestaShopLogger::addLog('CHIP: API returned invalid JSON for ' . $path . ' (status ' . $status . ')', 3, null, 'ChipApi', null, true);

            return false;
        }

        return $decoded;
    }

    /**
     * Create a purchase (payment).
     *
     * @param array $params payment params (see CHIP-API-SPEC.md)
     *
     * @return array|false purchase data, or false on error
     */
    public function createPurchase(array $params): array|false
    {
        return $this->request('POST', '/purchases/', $params);
    }

    /**
     * Fetch a purchase by ID.
     *
     * @return array|false purchase data, or false on error
     */
    public function getPurchase(string $purchase_id): array|false
    {
        if ($purchase_id === '') {
            return false;
        }

        return $this->request('GET', '/purchases/' . rawurlencode($purchase_id) . '/');
    }

    /**
     * Refund a purchase. Amount is in sen (minor units).
     *
     * @return array|false refund data, or false on error
     */
    public function refundPurchase(string $purchase_id, int $amount_sen): array|false
    {
        if ($purchase_id === '' || $amount_sen <= 0) {
            return false;
        }

        return $this->request('POST', '/purchases/' . rawurlencode($purchase_id) . '/refund/', [
            'amount' => $amount_sen,
        ]);
    }

    /**
     * List available payment methods for the brand.
     * `amount` is mandatory (in sen); use 1000 (RM 10) as the safe default for
     * availability checks so that all methods are returned (see CHIP-API-SPEC.md).
     *
     * @return array|false list of payment methods, or false on error
     */
    public function getPaymentMethods(int $amount_sen = 1000, string $currency = '', string $language = ''): array|false
    {
        $query = [
            'brand_id' => $this->brand_id,
            'amount' => $amount_sen,
        ];
        if ($currency !== '') {
            $query['currency'] = $currency;
        }
        if ($language !== '') {
            $query['language'] = $language;
        }

        return $this->request('GET', '/payment_methods/', [], $query);
    }

    /**
     * Resolve the configured payment method whitelist against the merchant's
     * actual /payment_methods/ response, with preferred-method priority for
     * the DuitNow QR and ShopeePay groups (mirrors chip-for-fluent-cart):
     *
     *   - DuitNow QR group: dnqr wins when both {duitnow_qr, dnqr} are present.
     *   - Shopee Pay group: shopee_pay wins when both {razer_shopeepay, shopee_pay}
     *     are present; razer_shopeepay is the fallback.
     *
     * @param array  $whitelist Configured payment_method_whitelist.
     * @param string $currency  Order currency code (e.g. 'MYR').
     * @param int    $amount    Order total in sen (e.g. 12345 = RM 123.45).
     *
     * @return array Final whitelist to send to CHIP.
     */
    public function resolvePaymentMethodGroups(array $whitelist, string $currency, int $amount): array
    {
        $duitnow_group = ['duitnow_qr', 'dnqr'];
        $shopee_group = ['razer_shopeepay', 'shopee_pay'];

        $has_dnqr = count(array_intersect($whitelist, $duitnow_group)) > 0;
        $has_shopee = count(array_intersect($whitelist, $shopee_group)) > 0;

        // Short-circuit: no group member configured -> return untouched.
        if (!$has_dnqr && !$has_shopee) {
            return $whitelist;
        }

        $expanded = $whitelist;
        if ($has_dnqr) {
            $expanded = array_values(array_unique(array_merge($expanded, $duitnow_group)));
        }
        if ($has_shopee) {
            $expanded = array_values(array_unique(array_merge($expanded, $shopee_group)));
        }

        $response = $this->getPaymentMethods($amount, $currency, '');
        if (!is_array($response) || !isset($response['available_payment_methods'])) {
            // API failed -> fallback to expanded whitelist unchanged.
            return $expanded;
        }
        $available = $response['available_payment_methods'];

        $resolved_dnqr = $has_dnqr ? array_values(array_intersect($duitnow_group, $available)) : [];
        $resolved_shopee = $has_shopee ? array_values(array_intersect($shopee_group, $available)) : [];

        // Priority: dnqr wins over duitnow_qr; shopee_pay wins over razer_shopeepay.
        if (in_array('dnqr', $resolved_dnqr, true)) {
            $resolved_dnqr = array_values(array_diff($resolved_dnqr, ['duitnow_qr']));
        }
        if (in_array('shopee_pay', $resolved_shopee, true)) {
            $resolved_shopee = array_values(array_diff($resolved_shopee, ['razer_shopeepay']));
        }

        $all_groups = array_merge($duitnow_group, $shopee_group);
        $final = array_values(array_diff($expanded, $all_groups));

        return array_merge($final, $resolved_dnqr, $resolved_shopee);
    }

    /**
     * Fetch the public key used to verify webhook signatures.
     * Result is cached in Configuration (CHIP_PUBLIC_KEY).
     *
     * @return string|false PEM public key
     */
    public function getPublicKey(): string|false
    {
        $cached = Configuration::get('CHIP_PUBLIC_KEY');
        if (!empty($cached) && openssl_pkey_get_public((string) $cached) !== false) {
            return (string) $cached;
        }

        $response = $this->request('GET', '/public_key/');
        if ($response === false || $response === null) {
            PrestaShopLogger::addLog('CHIP: Unable to fetch public key', 3, null, 'ChipApi', null, true);

            return false;
        }

        // The endpoint returns the PEM key either as a raw JSON string
        // ("-----BEGIN PUBLIC KEY-----\n...") or as {"key": "..."}.
        $key = '';
        if (is_array($response)) {
            $key = isset($response['key']) ? (string) $response['key'] : '';
        } elseif (is_string($response)) {
            $key = $response;
        }
        if ($key === '') {
            PrestaShopLogger::addLog('CHIP: Unable to fetch public key', 3, null, 'ChipApi', null, true);

            return false;
        }

        // Normalize escaped newlines (mirrors the WooCommerce get_public_key behavior)
        $key = str_replace(['\r\n', '\n'], ["\r\n", "\n"], $key);
        if (openssl_pkey_get_public($key) === false) {
            PrestaShopLogger::addLog('CHIP: Fetched public key is not a valid PEM key', 3, null, 'ChipApi', null, true);

            return false;
        }
        Configuration::updateValue('CHIP_PUBLIC_KEY', $key);

        return $key;
    }

    /**
     * Verify the X-Signature header against the raw callback body.
     *
     * @param string $content   raw request body
     * @param string $signature base64 encoded signature from X-Signature header
     */
    public function verifySignature(string $content, string $signature): bool
    {
        $public_key = $this->getPublicKey();
        if ($public_key === false) {
            return false;
        }

        $decoded = base64_decode($signature, true);
        if ($decoded === false || $decoded === '') {
            return false;
        }

        return openssl_verify($content, $decoded, $public_key, 'sha256WithRSAEncryption') === 1;
    }
}
