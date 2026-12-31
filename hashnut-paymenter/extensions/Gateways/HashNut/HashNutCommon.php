<?php
/**
 * HashNut shared PHP library, version 1 — for billing systems that aren't WordPress (FOSSBilling, Paymenter, WHMCS).
 *
 * One file, no dependencies besides curl and hash. Each integration ships an identical copy (the unit tests compare them
 * with this source of truth). Class names carry the version, so two integrations loading the same version don't clash.
 * The money rules are the same as the WordPress library:
 *  - an order is created for the invoice amount converted to USD, with the platform record in metadata.ref;
 *  - a payment counts only when the HashNut order is paid AND its id, amount and ref match what was stored;
 *  - webhooks: HMAC-SHA256 over "<t>.<raw body>", 5 minutes, empty secrets never match.
 *
 * @package HashNut_Common_PHP
 */

namespace HashNut\Common\V1;

if (!class_exists(__NAMESPACE__ . '\\Api', false)) {

    /** Minimal client for the HashNut merchant API (/v1). Returns ['ok'=>true,'data'=>…] or ['ok'=>false,'status','code','message']. */
    class Api
    {
        const DEFAULT_BASE = 'https://api.hashnut.com/lite';

        private $base;
        private $key;
        private $ua;

        public function __construct($baseUrl, $key, $userAgent)
        {
            $this->base = self::root($baseUrl);
            $this->key = (string) $key;
            $this->ua = (string) $userAgent;
        }

        /** "https://host" → "https://host/v1"; "…/v1" stays; empty → the default. */
        public static function root($baseUrl)
        {
            $b = rtrim(trim((string) $baseUrl), '/');
            if ($b === '') {
                $b = self::DEFAULT_BASE;
            }
            if (!preg_match('#/v1$#', $b)) {
                $b .= '/v1';
            }
            return $b;
        }

        public function createOrder(array $body, $idempotencyKey)
        {
            return $this->request('POST', '/orders', $body, $idempotencyKey);
        }

        public function getOrder($id)
        {
            return $this->request('GET', '/orders/' . rawurlencode((string) $id));
        }

        public function cancelOrder($id)
        {
            return $this->request('POST', '/orders/' . rawurlencode((string) $id) . '/cancel', array());
        }

        /** Cheap read-only request so HashNut's Apps page shows the integration as connected. Result ignored by callers. */
        public function ping()
        {
            return $this->request('GET', '/orders?limit=1', null, null, 3);
        }

        public function request($method, $path, $body = null, $idem = null, $timeout = 20)
        {
            if (!function_exists('curl_init')) {
                return array('ok' => false, 'status' => 0, 'code' => 'no_curl', 'message' => 'The PHP curl extension is required.');
            }
            $headers = array('Authorization: Bearer ' . $this->key, 'Accept: application/json', 'User-Agent: ' . $this->ua);
            $ch = curl_init($this->base . $path);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $timeout));
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            }
            if ($idem) {
                $headers[] = 'Idempotency-Key: ' . $idem;
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw = curl_exec($ch);
            if ($raw === false) {
                $err = curl_error($ch);
                curl_close($ch);
                return array('ok' => false, 'status' => 0, 'code' => 'unreachable', 'message' => 'Could not reach HashNut: ' . $err);
            }
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $data = json_decode($raw, true);
            if ($code < 200 || $code >= 300) {
                $e = is_array($data) && isset($data['error']) && is_array($data['error']) ? $data['error'] : array();
                return array('ok' => false, 'status' => $code, 'code' => isset($e['code']) ? (string) $e['code'] : 'http_' . $code, 'message' => isset($e['message']) ? (string) $e['message'] : 'HTTP ' . $code);
            }
            if (!is_array($data)) {
                return array('ok' => false, 'status' => $code, 'code' => 'bad_response', 'message' => 'Unexpected response from HashNut.');
            }
            return array('ok' => true, 'data' => $data);
        }
    }

    /** Webhook signature: header "HashNut-Signature: t=<unix>,v1=<hex>", hex = HMAC-SHA256(secret, "<t>.<raw body>"). */
    class Signature
    {
        const TOLERANCE = 300;

        /** @return string[]|array{error:string} matching environments, or ['error' => …] */
        public static function verify($raw, $header, array $secrets, $now = null)
        {
            $now = $now === null ? time() : (int) $now;
            $t = null;
            $sigs = array();
            foreach (explode(',', (string) $header) as $part) {
                $kv = explode('=', trim($part), 2);
                if (count($kv) !== 2) {
                    continue;
                }
                if ($kv[0] === 't' && ctype_digit($kv[1])) {
                    $t = (int) $kv[1];
                } elseif ($kv[0] === 'v1') {
                    $sigs[] = strtolower($kv[1]);
                }
            }
            if ($t === null || !$sigs) {
                return array('error' => 'bad_signature');
            }
            if (abs($now - $t) > self::TOLERANCE) {
                return array('error' => 'stale_signature');
            }
            $envs = array();
            foreach ($secrets as $env => $secret) {
                if ((string) $secret === '') {
                    continue;
                }
                $expected = hash_hmac('sha256', $t . '.' . $raw, (string) $secret);
                foreach ($sigs as $s) {
                    if (hash_equals($expected, $s)) {
                        $envs[] = $env;
                        break;
                    }
                }
            }
            return $envs ? $envs : array('error' => 'bad_signature');
        }

        public static function failed($result)
        {
            return isset($result['error']);
        }

        /** A verified body → ['type','id','object'] or null. */
        public static function parse($raw, $eventIdHeader = '')
        {
            $evt = json_decode((string) $raw, true);
            if (!is_array($evt) || empty($evt['type']) || !isset($evt['data']['object']) || !is_array($evt['data']['object'])) {
                return null;
            }
            return array('type' => (string) $evt['type'], 'id' => isset($evt['id']) ? (string) $evt['id'] : (string) $eventIdHeader, 'object' => $evt['data']['object']);
        }
    }

    /** Money rules shared by every integration. */
    class Payment
    {
        /** Amount → USD, rounded UP to the cent (never undercharge); at least 0.01; bad rate → 0. */
        public static function toUsd($amount, $rate)
        {
            if ($rate <= 0) {
                return 0.0;
            }
            $cents = (int) ceil(round((float) $amount / (float) $rate * 100, 6));
            return (float) max(1, $cents) / 100;
        }

        /**
         * Does this HashNut order pay this record?
         *
         * @param array $obj      HashNut order (webhook data.object or GET /v1/orders/:id)
         * @param array $expected id (HashNut order id stored), usd (amount it was created for), ref ("fossbilling:12")
         * @return string '' when it does, else the reason
         */
        public static function checkPaid(array $obj, array $expected)
        {
            $status = isset($obj['status']) ? (string) $obj['status'] : '';
            if ($status !== 'paid') {
                return 'not paid (' . ($status !== '' ? $status : 'no status') . ')';
            }
            $id = isset($obj['id']) ? (string) $obj['id'] : '';
            if ($id === '' || !hash_equals((string) $expected['id'], $id)) {
                return 'order id mismatch';
            }
            $amount = isset($obj['amount']) && is_numeric($obj['amount']) ? (float) $obj['amount'] : -1.0;
            if (abs($amount - (float) $expected['usd']) > 0.005) {
                return 'amount mismatch';
            }
            $ref = isset($obj['metadata']['ref']) ? (string) $obj['metadata']['ref'] : '';
            if (!hash_equals((string) $expected['ref'], $ref)) {
                return 'reference mismatch';
            }
            return '';
        }

        /** Finished without money: expired or canceled with nothing received. */
        public static function isDead(array $obj)
        {
            $status = isset($obj['status']) ? (string) $obj['status'] : '';
            $got = isset($obj['amount_received']) ? (float) $obj['amount_received'] : 0.0;
            return in_array($status, array('expired', 'canceled', 'cancelled'), true) && $got <= 0;
        }

        /** Transaction hashes of a HashNut order. */
        public static function txHashes(array $obj)
        {
            $out = array();
            foreach (isset($obj['transactions']) && is_array($obj['transactions']) ? $obj['transactions'] : array() as $t) {
                if (is_array($t) && !empty($t['hash'])) {
                    $out[] = (string) $t['hash'];
                }
            }
            return $out;
        }
    }

    /** Store currency → USD rate. USD 1:1; NGN from HashNut's rate service; anything else: not here (the caller converts with its own rates or refuses). */
    class Rates
    {
        public static function supported($currency)
        {
            return in_array(strtoupper((string) $currency), array('USD', 'NGN'), true);
        }

        /** @return array{ok:bool,rate?:float,source?:string,error?:string} */
        public static function quote($currency, $apiBase)
        {
            $currency = strtoupper((string) $currency);
            if ($currency === 'USD') {
                return array('ok' => true, 'rate' => 1.0, 'source' => 'usd');
            }
            if ($currency !== 'NGN') {
                return array('ok' => false, 'error' => 'unsupported_currency');
            }
            if (!function_exists('curl_init')) {
                return array('ok' => false, 'error' => 'rate_unavailable');
            }
            $ch = curl_init(Api::root($apiBase) . '/rates/usdt-ngn');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array('Accept: application/json'));
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $d = $code === 200 ? json_decode((string) $raw, true) : null;
            $rate = is_array($d) && isset($d['object'], $d['rate']) && $d['object'] === 'rate' && (!isset($d['status']) || $d['status'] !== 'unavailable') && is_numeric($d['rate']) ? (float) $d['rate'] : 0.0;
            if ($rate < 100 || $rate > 100000) {
                return array('ok' => false, 'error' => 'rate_unavailable');
            }
            return array('ok' => true, 'rate' => $rate, 'source' => 'hashnut:' . (isset($d['source']) ? preg_replace('/[^a-z0-9_(),:.-]/', '', strtolower((string) $d['source'])) : 'rate'));
        }
    }
}
