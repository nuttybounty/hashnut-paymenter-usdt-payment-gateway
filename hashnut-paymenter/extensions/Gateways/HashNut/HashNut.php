<?php

namespace Paymenter\Extensions\Gateways\HashNut;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use HashNut\Common\V1\Api as HashNutApi;
use HashNut\Common\V1\Payment as HashNutPayment;
use HashNut\Common\V1\Rates as HashNutRates;
use HashNut\Common\V1\Signature as HashNutSignature;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;

require_once __DIR__ . '/HashNutCommon.php';

/**
 * HashNut for Paymenter 0.1.0 — clients pay invoices in USDT / USDC.
 *
 * Pay: a HashNut order is created for the amount due, converted to USD, and recorded in this extension's own table
 * (hashnut_payments: invoice, HashNut order id, USD amount, invoice amount) — not as an invoice transaction, so the
 * invoice keeps its Pay Now button if the client leaves the HashNut page. The open order is reused while it has time
 * left. Webhook (signed, /extensions/gateways/hashnut/webhook): the payment is added only when the HashNut order is paid
 * AND its id, USD amount and invoice match that row; the row is claimed atomically, and Paymenter's addPayment() is keyed
 * on the HashNut order id, so a replayed webhook can't credit twice. Renewals: Paymenter issues renewal invoices before the due
 * date as usual; the client pays them here (crypto can't be charged automatically).
 */
#[ExtensionMeta(
    name: 'HashNut (USDT / USDC)',
    description: 'Clients pay invoices in USDT or USDC on the HashNut payment page; the money goes straight to your own wallet.',
    version: '0.1.0',
    author: 'HashNut',
    url: 'https://hashnut.com/',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0zMCAwIDI0MCAyNDAiIHdpZHRoPSI0OCIgaGVpZ2h0PSI0OCIgcm9sZT0iaW1nIiBhcmlhLWxhYmVsPSJIYXNoTnV0Ij4KICA8ZyB0cmFuc2Zvcm09Im1hdHJpeCgxLjMzMzMzMzMsMCwwLC0xLjMzMzMzMzMsMCwzMzMuMzMzMzMpIj4KICAgIDxnPgogICAgICA8Zz4KICAgICAgICA8ZyB0cmFuc2Zvcm09InRyYW5zbGF0ZSg3MS4wMDM5LDIwOC41KSI+CiAgICAgICAgICA8cGF0aCBzdHlsZT0iZmlsbDojMDFiNjliIiBkPSJNIDAsMCBDIDMuMzk0LDQuNjk2IDkuMTQ1LDExLjI3MSAxNi4xNDcsMTMuNzU4IDE1LjA4OSwxOC4xNDMgNi4yMjMsMjUuOTM3IDAuNjE4LDI0LjU3MyAtNC4wNCwxOS44MjUgLTkuNTQ0LDkuNzM4IC0xMC45ODcsMC4xNTMgYyAtMjcuMjExLC0xLjQ4OCAtNTIuNjc2LC0xNi41MzEgLTUyLjY3NiwtMzEuODU0IDAsLTYuMjE2IDMuNzY3LC0xMS42NDIgMTEuMTk1LC0xNi4xMjYgMy43ODgsLTIuMjg4IDguNDMxLC00LjI1IDEzLjgwMywtNS44MzIgOS4zMDgsLTIuNzUyIDIwLjY5LC00LjI2NyAzMi4wNTQsLTQuMjY3IDExLDAgMjEuNTU5LDEuMzI5IDMwLjY0OSwzLjg1MSB2IDAuMTQxIGMgMCw0LjQxMyAtMC43MTYsNy41NjkgLTIuMjk5LDEwLjAwOCAtOC4xNTEsLTIuMzM2IC0xNy45MTYsLTMuNTY3IC0yOC4zNSwtMy41NjcgLTExLjAzMSwwIC0yMS4zMSwxLjM3NCAtMjkuNzI2LDMuOTczIC01LjkzMiwxLjgyOSAtMTAuODQxLDQuMjQxIC0xMy44MjMsNi43OTMgLTIuMDM1LDEuNzI3IC0zLjA3LDMuNDE5IC0zLjA3LDUuMDI2IDAsNi4zOTUgMTguMDkyLDIxLjU0NSA0Ni42MTksMjEuNTQ1IDI4LjUyMSwwIDQ2LjYxMSwtMTUuMTUgNDYuNjExLC0yMS41NDUgMCwtMS4yNCAtMC42MTUsLTIuNTMzIC0xLjgzMiwtMy44NTcgMS43NDMsLTMuMTIxIDIuOTY2LC02LjY0OCAzLjY1MiwtMTAuNTMyIDcuMDQyLDUuMTUyIDguNjEzLDEwLjU3NyA4LjYxMywxNC4zODkgQyA1MC40MzMsLTE2Ljc5OSAyNi4zNSwtMi4xNjMgMCwwIiAvPgogICAgICAgIDwvZz4KICAgICAgICA8ZyB0cmFuc2Zvcm09InRyYW5zbGF0ZSgxMDQuOTUyMSwxNzIuMjEyOSkiPgogICAgICAgICAgPHBhdGggc3R5bGU9ImZpbGw6IzAxYjY5YiIgZD0ibSAwLDAgYyAtOS41MiwxNC45OTUgLTMyLjA3LDE0Ljk5NSAtNDAuNTYsMTQuOTk1IC04LjE5NCwwIC0yOS40OTEsMC4wMDEgLTM5LjUyMSwtMTMuNDc4IDIuMzk2LC0xLjYzOCA1LjgxNywtMy4yMzMgOS43NjIsLTQuNTM5IDUuMTExLDUuMjM1IDE0LjM5NSw3LjU4NCAyOS43NTksNy41ODQgMTYuMzMzLDAgMjUuNzkzLC0yLjY1NyAzMC42NzUsLTguNjE2IDIuNzExLC0zLjI4OSAzLjk3NSwtNy42MDkgMy45NzUsLTEzLjU5MiAwLC0wLjU3NiAtMC4wMTcsLTEuMTYxIC0wLjA0MSwtMS43NDUgLTAuODY1LC0yMS4xODEgLTE3LjMzMywtNDguMDU1IC0zNC42MDksLTQ4LjA1NSAtOC4xNjIsMCAtMTYuODUzLDYuMDU5IC0yMy44NDYsMTYuNjI2IC02LjAzLDkuMTEzIC05Ljk3LDIwLjIyNCAtMTAuNjg5LDMwLjAyMSAtMy44OTYsMS4yMTkgLTcuNDI2LDIuNjQxIC0xMC41NDIsNC4yNDcgLTAuMDA5LC0wLjM2MyAtMC4wMTIsLTAuNzI4IC0wLjAxMiwtMS4wOTQgMCwtMTIuNSA0LjY4OCwtMjcuMDUyIDEyLjU0MSwtMzguOTI4IDkuMDk1LC0xMy43NDQgMjAuNjU0LC0yMS4zMTQgMzIuNTQ4LC0yMS4zMTQgMTEuODg5LDAgMjMuNDQ2LDcuNTcgMzIuNTQxLDIxLjMxNCA3Ljg1MywxMS44NzYgMTIuNTQxLDI2LjQyOCAxMi41NDEsMzguOTI4IDAsMS40NCAtMC4wNjQsMi44NjEgLTAuMTkyLDQuMjIyIEMgMy44MywtOC4yNTMgMi4zNzMsLTMuNzM0IDAsMCIgLz4KICAgICAgICA8L2c+CiAgICAgIDwvZz4KICAgIDwvZz4KICA8L2c+Cjwvc3ZnPg=='
)]
class HashNut extends Gateway
{
    const VERSION = '0.1.0';

    public function boot()
    {
        require __DIR__ . '/routes.php';
        View::addNamespace('gateways.hashnut', __DIR__ . '/resources/views');
    }

    /** A message in Paymenter's payment dialog (instead of an error page). */
    private function message(string $text)
    {
        return view('gateways.hashnut::message', ['message' => $text]);
    }

    public function getConfig($values = [])
    {
        return [
            ['name' => 'test_mode', 'label' => 'Sandbox (test networks)', 'type' => 'checkbox', 'required' => false],
            ['name' => 'sandbox_key', 'label' => 'Sandbox secret key (HashNut → Developers → API keys)', 'type' => 'password', 'required' => false],
            ['name' => 'sandbox_webhook_secret', 'label' => 'Sandbox webhook signing secret', 'type' => 'password', 'required' => false],
            ['name' => 'production_key', 'label' => 'Production secret key', 'type' => 'password', 'required' => false],
            ['name' => 'production_webhook_secret', 'label' => 'Production webhook signing secret', 'type' => 'password', 'required' => false],
            ['name' => 'api_base', 'label' => 'API address (leave as https://api.hashnut.com/lite unless HashNut support asks)', 'type' => 'text', 'required' => false],
        ];
    }

    private function mode(): string
    {
        return $this->config('test_mode') ? 'sandbox' : 'production';
    }

    private function apiBase(): string
    {
        $b = trim((string) $this->config('api_base'));

        return $b !== '' ? $b : HashNutApi::DEFAULT_BASE;
    }

    /** This extension's table (created on first use). */
    private function table(): void
    {
        if (Schema::hasTable('hashnut_payments')) {
            return;
        }
        Schema::create('hashnut_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->index();
            $t->string('hashnut_id', 64)->unique();
            $t->string('mode', 16);
            $t->decimal('usd', 18, 2);
            $t->decimal('total', 18, 2);
            $t->string('currency', 8);
            $t->text('url');
            $t->string('status', 16)->default('open');
            $t->timestamps();
        });
    }

    private function api(): ?HashNutApi
    {
        $key = trim((string) $this->config($this->mode() . '_key'));

        return $key === '' ? null : new HashNutApi($this->apiBase(), $key, 'HashNut-Paymenter/' . self::VERSION . '; ' . url('/'));
    }

    /**
     * Return the HashNut payment page URL (Paymenter redirects the client there).
     */
    public function pay(Invoice $invoice, $total)
    {
        $api = $this->api();
        if (!$api) {
            return $this->message('Crypto payments aren\'t set up yet. Please choose another payment method.');
        }
        $total = round((float) $total, 2);
        $currency = strtoupper((string) $invoice->currency_code);
        $q = HashNutRates::quote($currency, $this->apiBase());
        if (empty($q['ok'])) {
            return $this->message(($q['error'] ?? '') === 'unsupported_currency' ? 'Crypto payments aren\'t available for ' . $currency . ' invoices.' : 'The exchange rate isn\'t available right now. Please try again in a minute.');
        }
        $usd = HashNutPayment::toUsd($total, $q['rate']);
        $this->table();
        // Reuse the open HashNut order for this invoice while it has time left.
        $open = DB::table('hashnut_payments')->where('invoice_id', $invoice->id)->where('mode', $this->mode())->where('status', 'open')->orderByDesc('id')->first();
        if ($open) {
            $cur = $api->getOrder($open->hashnut_id);
            $o = $cur['ok'] ? $cur['data'] : [];
            $stillOpen = ($o['status'] ?? '') === 'open' && (float) ($o['amount_received'] ?? 0) <= 0;
            if ($stillOpen && abs((float) $open->usd - $usd) < 0.005 && (int) ($o['expires_at'] ?? 0) - time() > 120) {
                return $open->url;
            }
            if ($stillOpen) {
                $api->cancelOrder($open->hashnut_id);
            }
            DB::table('hashnut_payments')->where('id', $open->id)->where('status', 'open')->update(['status' => $stillOpen ? 'replaced' : 'expired', 'updated_at' => now()]);
        }
        $attempt = DB::table('hashnut_payments')->where('invoice_id', $invoice->id)->count() + 1;
        $back = route('invoices.show', $invoice);
        $res = $api->createOrder([
            'amount' => $usd,
            'description' => 'Invoice #' . ($invoice->number ?: $invoice->id),
            'merchant_order_id' => substr(preg_replace('/[^A-Za-z0-9_-]/', '-', 'pm-' . ($invoice->number ?: $invoice->id)), 0, 64),
            'redirect_url' => $back,
            'cancel_url' => $back,
            'metadata' => [
                'ref' => 'paymenter:' . $invoice->id,
                'invoice' => (string) ($invoice->number ?: $invoice->id),
                'total' => number_format($total, 2, '.', ''),
                'currency' => $currency,
                'rate' => (string) round((float) $q['rate'], 6),
                'rate_src' => (string) $q['source'],
                'store' => (string) parse_url(url('/'), PHP_URL_HOST),
            ],
        ], sprintf('hnpm-%s-%d-%d-%d', substr(md5(url('/')), 0, 8), $invoice->id, $attempt, (int) round($usd * 100)));
        if (!$res['ok'] || empty($res['data']['id']) || empty($res['data']['url'])) {
            return $this->message('We couldn\'t start the crypto payment. Please try again, or choose another payment method.');
        }
        DB::table('hashnut_payments')->insert(['invoice_id' => $invoice->id, 'hashnut_id' => (string) $res['data']['id'], 'mode' => $this->mode(), 'usd' => $usd, 'total' => $total, 'currency' => $currency, 'url' => (string) $res['data']['url'], 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        return $res['data']['url'];
    }

    /**
     * POST /extensions/gateways/hashnut/webhook
     */
    public function webhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $envs = HashNutSignature::verify($raw, (string) $request->header('HashNut-Signature'), [
            'sandbox' => (string) $this->config('sandbox_webhook_secret'),
            'production' => (string) $this->config('production_webhook_secret'),
        ]);
        if (HashNutSignature::failed($envs)) {
            return response()->json(['error' => $envs['error']], 400);
        }
        $evt = HashNutSignature::parse($raw, (string) $request->header('HashNut-Event-Id'));
        if (!$evt || strpos($evt['type'], 'order.') !== 0) {
            return response()->json(['received' => true, 'result' => 'ignored']);
        }
        $obj = $evt['object'];
        $this->table();
        $row = DB::table('hashnut_payments')->where('hashnut_id', (string) ($obj['id'] ?? ''))->first();
        if (!$row || ($obj['metadata']['ref'] ?? '') !== 'paymenter:' . $row->invoice_id) {
            return response()->json(['received' => true, 'result' => 'unknown order']);
        }
        if (!in_array($row->mode, $envs, true)) {
            return response()->json(['received' => true, 'result' => 'wrong environment']);
        }
        if ($row->status === 'paid') {
            return response()->json(['received' => true, 'result' => 'already paid']);
        }
        $why = HashNutPayment::checkPaid($obj, ['id' => $row->hashnut_id, 'usd' => (float) $row->usd, 'ref' => 'paymenter:' . $row->invoice_id]);
        if ($why !== '') {
            if (($obj['status'] ?? '') === 'paid') {
                return response()->json(['received' => true, 'result' => 'rejected: ' . $why]);
            }
            if (HashNutPayment::isDead($obj)) {
                DB::table('hashnut_payments')->where('id', $row->id)->where('status', 'open')->update(['status' => 'expired', 'updated_at' => now()]);

                return response()->json(['received' => true, 'result' => 'expired']);
            }

            return response()->json(['received' => true, 'result' => 'waiting (' . ($obj['status'] ?? '') . ')']);
        }
        // Claim it atomically: a replayed or concurrent webhook can't add the payment twice.
        $claimed = DB::table('hashnut_payments')->where('id', $row->id)->where('status', '<>', 'paid')->update(['status' => 'paid', 'updated_at' => now()]);
        if (!$claimed) {
            return response()->json(['received' => true, 'result' => 'already paid']);
        }
        ExtensionHelper::addPayment($row->invoice_id, 'HashNut', $row->total, transactionId: $row->hashnut_id);

        return response()->json(['received' => true, 'result' => 'paid']);
    }
}
