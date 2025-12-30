<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class MidtransService
{
    public function snapJsUrl(bool $isProduction): string
    {
        return $isProduction
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    public function statusApiBaseUrl(bool $isProduction): string
    {
        return $isProduction
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }

    public function createSnapToken(Order $order): string
    {
        $cfg = (array) config('services.midtrans', []);
        $serverKey = (string) ($cfg['server_key'] ?? '');
        $isProduction = (bool) ($cfg['is_production'] ?? false);
        $verifySsl = (bool) ($cfg['verify_ssl'] ?? true);

        if ($serverKey === '') {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diatur.');
        }

        $baseUrl = $isProduction
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';

        $order->loadMissing(['user', 'items']);

        $itemDetails = $order->items->map(function (OrderItem $it) {
            return [
                'id' => (string) $it->product_id,
                'price' => (int) $it->price,
                'quantity' => (int) $it->qty,
                'name' => (string) $it->product_title,
            ];
        })->values()->all();

        // Add shipping cost as a line item if it exists
        if ($order->shipping_cost > 0) {
            $itemDetails[] = [
                'id' => 'SHIPPING',
                'price' => (int) $order->shipping_cost,
                'quantity' => 1,
                'name' => 'Ongkos Kirim',
            ];
        }

        // Midtrans "gross_amount" must equal sum of item_details
        $calculatedTotal = array_reduce($itemDetails, function ($carry, $item) {
            return $carry + ($item['price'] * $item['quantity']);
        }, 0);

        // If mismatch (e.g. from discounts not applied to items), fallback to single item
        if ($calculatedTotal !== (int) $order->grand_total || count($itemDetails) === 0) {
            $itemDetails = [
                [
                    'id' => (string) $order->code,
                    'price' => (int) $order->grand_total,
                    'quantity' => 1,
                    'name' => 'Pesanan '.$order->code,
                ],
            ];
        }

        $payload = [
            'transaction_details' => [
                'order_id' => (string) $order->code,
                'gross_amount' => (int) $order->grand_total,
            ],
            'item_details' => $itemDetails,
            'customer_details' => [
                'first_name' => (string) ($order->user?->name ?? 'Pelanggan'),
                'email' => (string) ($order->user?->email ?? ''),
            ],
            'callbacks' => [
                'finish' => route('storefront.checkout.success', ['code' => $order->code]),
            ],
        ];

        Log::info('midtrans.snap.create.request', [
            'order_code' => (string) $order->code,
            'gross_amount' => (int) $order->grand_total,
            'items_count' => count($itemDetails),
            'is_production' => $isProduction,
            'verify_ssl' => $verifySsl,
        ]);

        $http = Http::timeout(3)->withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic '.base64_encode($serverKey.':'),
        ]);

        if (!$verifySsl && !$isProduction) {
            Log::warning('midtrans.snap.create.ssl_verification_disabled', [
                'order_code' => (string) $order->code,
            ]);
            $http = $http->withoutVerifying();
        }

        try {
            $res = $http->post($baseUrl.'/snap/v1/transactions', $payload);
        } catch (\Throwable $e) {
            Log::error('midtrans.snap.create.exception', [
                'order_code' => (string) $order->code,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }

        $httpStatus = (int) $res->status();
        if ($httpStatus < 200 || $httpStatus >= 300) {
            Log::warning('midtrans.snap.create.http_error', [
                'order_code' => (string) $order->code,
                'http_status' => $httpStatus,
            ]);
            throw new \RuntimeException('Gagal membuat transaksi Midtrans: HTTP '.$httpStatus);
        }

        $json = (array) $res->json();
        $token = (string) ($json['token'] ?? '');

        if ($token === '') {
            Log::warning('midtrans.snap.create.missing_token', [
                'order_code' => (string) $order->code,
            ]);
            throw new \RuntimeException('Midtrans tidak mengembalikan snap token.');
        }

        Log::info('midtrans.snap.create.success', [
            'order_code' => (string) $order->code,
            'http_status' => $httpStatus,
        ]);

        return $token;
    }

    public function fetchTransactionStatus(string $orderId): array
    {
        $cfg = (array) config('services.midtrans', []);
        $serverKey = (string) ($cfg['server_key'] ?? '');
        $isProduction = (bool) ($cfg['is_production'] ?? false);
        $verifySsl = (bool) ($cfg['verify_ssl'] ?? true);

        if ($serverKey === '') {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diatur.');
        }

        $baseUrl = $this->statusApiBaseUrl($isProduction);

        $http = Http::timeout(3)->withHeaders([
            'Accept' => 'application/json',
            'Authorization' => 'Basic '.base64_encode($serverKey.':'),
        ]);

        if (!$verifySsl && !$isProduction) {
            $http = $http->withoutVerifying();
        }

        Log::info('midtrans.status.fetch.request', [
            'order_id' => (string) $orderId,
            'is_production' => $isProduction,
            'verify_ssl' => $verifySsl,
        ]);

        $res = $http->get($baseUrl.'/v2/'.urlencode((string) $orderId).'/status');

        $httpStatus = (int) $res->status();
        if ($httpStatus < 200 || $httpStatus >= 300) {
            Log::warning('midtrans.status.fetch.http_error', [
                'order_id' => (string) $orderId,
                'http_status' => $httpStatus,
            ]);
            throw new \RuntimeException('Gagal cek status Midtrans: HTTP '.$httpStatus);
        }

        $json = (array) $res->json();
        Log::info('midtrans.status.fetch.success', [
            'order_id' => (string) $orderId,
            'http_status' => $httpStatus,
            'transaction_status' => (string) ($json['transaction_status'] ?? ''),
        ]);

        return $json;
    }

    public function syncOrderFromTransactionStatus(Order $order): array
    {
        // Use snap_token (which contains midtrans order_id with suffix) if available
        // Otherwise fallback to order code
        $orderId = (string) $order->snap_token;
        if ($orderId === '') {
            $orderId = (string) $order->code;
        }

        $previousStatus = (string) $order->status;

        $status = $this->fetchTransactionStatus($orderId);

        $payload = [
            'transaction_status' => (string) ($status['transaction_status'] ?? ''),
            'fraud_status' => (string) ($status['fraud_status'] ?? ''),
            'transaction_id' => (string) ($status['transaction_id'] ?? ''),
        ];

        $updates = $this->mapNotificationToOrderUpdates($order, $payload);
        $order->update($updates);

        Log::info('midtrans.status.sync.order_updated', [
            'order_id' => $orderId,
            'order_code' => (string) $order->code,
            'payment_status' => (string) ($updates['payment_status'] ?? ''),
            'status' => (string) ($updates['status'] ?? ''),
        ]);

        // Send email confirmation after successful payment (for localhost where webhook doesn't work)
        $newStatus = (string) ($updates['status'] ?? '');
        if ($newStatus === 'Dikemas' && $previousStatus === 'Menunggu Pembayaran') {
            try {
                $order->loadMissing(['user', 'items']);
                if ($order->user && $order->user->email && !$order->confirmation_email_sent) {
                    \Illuminate\Support\Facades\Mail::to($order->user->email)->send(new \App\Mail\OrderConfirmation($order));
                    $order->update(['confirmation_email_sent' => true]);
                    Log::info('midtrans.status.sync.email_sent', [
                        'order_code' => (string) $order->code,
                        'email' => $order->user->email,
                    ]);
                }
            } catch (\Exception $e) {
                Log::error('midtrans.status.sync.email_failed', [
                    'order_code' => (string) $order->code,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $updates;
    }

    public function verifyNotificationSignature(array $payload): bool
    {
        $cfg = (array) config('services.midtrans', []);
        $serverKey = (string) ($cfg['server_key'] ?? '');

        if ($serverKey === '') {
            return false;
        }

        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');

        if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
            return false;
        }

        $expectedSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);
        return hash_equals($expectedSignature, $signatureKey);
    }

    public function mapNotificationToOrderUpdates(Order $order, array $payload): array
    {
        $transactionStatus = (string) ($payload['transaction_status'] ?? '');
        $fraudStatus = (string) ($payload['fraud_status'] ?? '');
        $transactionId = (string) ($payload['transaction_id'] ?? '');

        $paymentStatus = 'pending';
        $nextOrderStatus = (string) $order->status;
        $paidAt = null;

        $shouldKeepProgressStatus = in_array((string) $order->status, ['Dikirim', 'Selesai', 'Dibatalkan'], true);

        if ($transactionStatus === 'capture') {
            if ($fraudStatus === 'challenge') {
                $paymentStatus = 'pending';
                $nextOrderStatus = 'Menunggu Pembayaran';
            } else {
                $paymentStatus = 'paid';
                $nextOrderStatus = $shouldKeepProgressStatus ? (string) $order->status : 'Dikemas';
                $paidAt = now();
            }
        } elseif ($transactionStatus === 'settlement') {
            $paymentStatus = 'paid';
            $nextOrderStatus = $shouldKeepProgressStatus ? (string) $order->status : 'Dikemas';
            $paidAt = now();
        } elseif ($transactionStatus === 'pending') {
            $paymentStatus = 'pending';
            $nextOrderStatus = 'Menunggu Pembayaran';
        } elseif (in_array($transactionStatus, ['deny', 'cancel', 'expire'], true)) {
            $paymentStatus = 'failed';
            $nextOrderStatus = 'Dibatalkan';
        } elseif (in_array($transactionStatus, ['refund', 'partial_refund'], true)) {
            $paymentStatus = 'refund';
            $nextOrderStatus = 'Dibatalkan';
        }

        $updates = [
            'payment_provider' => 'midtrans',
            'payment_status' => $paymentStatus,
            'midtrans_transaction_id' => ($transactionId !== '' ? $transactionId : $order->midtrans_transaction_id),
            'status' => $nextOrderStatus,
        ];

        if ($paidAt) {
            $updates['paid_at'] = $paidAt;
        }

        return $updates;
    }

    /**
     * Core API: Charge QRIS payment
     */
    public function chargeQris(Order $order): array
    {
        $cfg = (array) config('services.midtrans', []);
        $serverKey = (string) ($cfg['server_key'] ?? '');
        $isProduction = (bool) ($cfg['is_production'] ?? false);
        $verifySsl = (bool) ($cfg['verify_ssl'] ?? true);

        if ($serverKey === '') {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diatur.');
        }

        $baseUrl = $this->statusApiBaseUrl($isProduction);

        // Add unique suffix to avoid duplicate order_id error in Midtrans
        $uniqueOrderId = $order->code . '-' . substr(uniqid(), -6);

        $payload = [
            'payment_type' => 'qris',
            'transaction_details' => [
                'order_id' => $uniqueOrderId,
                'gross_amount' => (int) $order->grand_total,
            ],
            'qris' => [
                'acquirer' => 'gopay', // or 'airpay shopee'
            ],
        ];

        $http = Http::timeout(10)->withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic '.base64_encode($serverKey.':'),
        ]);

        if (!$verifySsl && !$isProduction) {
            $http = $http->withoutVerifying();
        }

        Log::info('midtrans.core.qris.request', [
            'order_code' => $order->code,
        ]);

        $res = $http->post($baseUrl.'/v2/charge', $payload);

        $httpStatus = (int) $res->status();
        $json = (array) $res->json();

        Log::info('midtrans.core.qris.response', [
            'order_code' => $order->code,
            'http_status' => $httpStatus,
            'transaction_status' => $json['transaction_status'] ?? '',
        ]);

        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new \RuntimeException('Gagal membuat QRIS: '.($json['status_message'] ?? 'HTTP '.$httpStatus));
        }

        // Extract QR code URL from actions
        $qrUrl = '';
        foreach (($json['actions'] ?? []) as $action) {
            if (($action['name'] ?? '') === 'generate-qr-code') {
                $qrUrl = $action['url'] ?? '';
                break;
            }
        }

        return [
            'order_id' => $uniqueOrderId,
            'transaction_id' => $json['transaction_id'] ?? '',
            'transaction_status' => $json['transaction_status'] ?? '',
            'qr_url' => $qrUrl,
            'expiry_time' => $json['expiry_time'] ?? '',
        ];
    }

    /**
     * Core API: Charge Bank Transfer (VA) payment
     */
    public function chargeBankTransfer(Order $order, string $bank): array
    {
        $cfg = (array) config('services.midtrans', []);
        $serverKey = (string) ($cfg['server_key'] ?? '');
        $isProduction = (bool) ($cfg['is_production'] ?? false);
        $verifySsl = (bool) ($cfg['verify_ssl'] ?? true);

        if ($serverKey === '') {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diatur.');
        }

        $allowedBanks = ['bca', 'bni', 'bri', 'mandiri', 'permata', 'cimb'];
        $bank = strtolower($bank);
        if (!in_array($bank, $allowedBanks, true)) {
            throw new \InvalidArgumentException('Bank tidak didukung: '.$bank);
        }

        $baseUrl = $this->statusApiBaseUrl($isProduction);

        // Add unique suffix to avoid duplicate order_id error in Midtrans
        $uniqueOrderId = $order->code . '-' . substr(uniqid(), -6);

        // Build payload based on bank
        if ($bank === 'mandiri') {
            // Mandiri uses echannel
            $payload = [
                'payment_type' => 'echannel',
                'transaction_details' => [
                    'order_id' => $uniqueOrderId,
                    'gross_amount' => (int) $order->grand_total,
                ],
                'echannel' => [
                    'bill_info1' => 'Payment for',
                    'bill_info2' => 'Order '.$order->code,
                ],
            ];
        } elseif ($bank === 'permata') {
            $payload = [
                'payment_type' => 'permata',
                'transaction_details' => [
                    'order_id' => $uniqueOrderId,
                    'gross_amount' => (int) $order->grand_total,
                ],
            ];
        } else {
            $payload = [
                'payment_type' => 'bank_transfer',
                'transaction_details' => [
                    'order_id' => $uniqueOrderId,
                    'gross_amount' => (int) $order->grand_total,
                ],
                'bank_transfer' => [
                    'bank' => $bank,
                ],
            ];
        }

        $http = Http::timeout(10)->withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic '.base64_encode($serverKey.':'),
        ]);

        if (!$verifySsl && !$isProduction) {
            $http = $http->withoutVerifying();
        }

        Log::info('midtrans.core.va.request', [
            'order_code' => $order->code,
            'bank' => $bank,
        ]);

        $res = $http->post($baseUrl.'/v2/charge', $payload);

        $httpStatus = (int) $res->status();
        $json = (array) $res->json();

        Log::info('midtrans.core.va.response', [
            'order_code' => $order->code,
            'bank' => $bank,
            'http_status' => $httpStatus,
            'transaction_status' => $json['transaction_status'] ?? '',
            'full_response' => $json, // Log full response for debugging
        ]);

        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new \RuntimeException('Gagal membuat VA: '.($json['status_message'] ?? 'HTTP '.$httpStatus));
        }

        // Extract VA number - improve extraction logic
        $vaNumber = '';
        if ($bank === 'mandiri') {
            // Mandiri bill payment
            $billKey = $json['bill_key'] ?? '';
            $billerCode = $json['biller_code'] ?? '';
            $vaNumber = $billerCode . $billKey;
        } elseif ($bank === 'permata') {
            $vaNumber = $json['permata_va_number'] ?? '';
        } else {
            // BCA, BNI, BRI, CIMB - check va_numbers array
            $vaNumbers = $json['va_numbers'] ?? [];
            if (!empty($vaNumbers)) {
                foreach ($vaNumbers as $va) {
                    $vaBank = strtolower($va['bank'] ?? '');
                    if ($vaBank === $bank) {
                        $vaNumber = $va['va_number'] ?? '';
                        break;
                    }
                }
                // If not found by bank name, just use first one
                if ($vaNumber === '' && count($vaNumbers) > 0) {
                    $vaNumber = $vaNumbers[0]['va_number'] ?? '';
                }
            }
        }

        Log::info('midtrans.core.va.extracted', [
            'order_code' => $order->code,
            'bank' => $bank,
            'va_number' => $vaNumber,
        ]);

        return [
            'order_id' => $uniqueOrderId,
            'transaction_id' => $json['transaction_id'] ?? '',
            'transaction_status' => $json['transaction_status'] ?? '',
            'va_number' => $vaNumber,
            'bank' => $bank,
            'expiry_time' => $json['expiry_time'] ?? '',
            'bill_key' => $json['bill_key'] ?? '',
            'biller_code' => $json['biller_code'] ?? '',
        ];
    }
}
