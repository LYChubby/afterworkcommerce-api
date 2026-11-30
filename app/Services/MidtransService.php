<?php

namespace App\Services;

use App\Contracts\SnapGateway;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Midtrans\Config;
use RuntimeException;

class MidtransService
{
    public function createPayment(User $user, int $orderId): Payment
    {
        $lock = Cache::lock(
            'midtrans-payment-init:order:'.$orderId,
            180
        );

        if (! $lock->get()) {
            throw new RuntimeException(
                'Pembayaran sedang diproses. Silakan coba kembali.'
            );
        }

        try {
            // Prepare payment inside a database transaction.
            $prepared = DB::transaction(function () use (
                $user,
                $orderId
            ) {
                $order = Order::query()
                    ->where('user_id', $user->id)
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->with(['items', 'payments'])
                    ->firstOrFail();

                if (
                    $order->status !== 'pending' ||
                    $order->payment_status !== 'pending'
                ) {
                    throw new RuntimeException(
                        'Pesanan tidak dapat dibayar.'
                    );
                }

                if (
                    ! $order->payment_deadline_at ||
                    $order->payment_deadline_at->isPast()
                ) {
                    throw new RuntimeException(
                        'Batas waktu pembayaran telah berakhir.'
                    );
                }

                $existingPayment = $order->payments()
                    ->where('provider', 'midtrans')
                    ->whereIn('status', ['pending', 'initializing'])
                    ->latest('id')
                    ->first();

                // Return existing Snap payment without calling gateway.
                if ($existingPayment?->snap_token) {
                    if ($existingPayment->status === 'initializing') {
                        $existingPayment->status = 'pending';
                        $existingPayment->save();
                    }

                    return [
                        'payment' => $existingPayment->fresh(),
                        'params' => null,
                    ];
                }

                $this->configureMidtrans();

                $providerOrderId = $existingPayment?->provider_order_id
                    ?? (
                        $order->order_number
                        .'-P-'
                        .Str::upper(Str::random(6))
                    );

                $grossAmount = (int) round(
                    (float) $order->grand_total
                );

                if ($grossAmount <= 0) {
                    throw new RuntimeException(
                        'Nominal pembayaran tidak valid.'
                    );
                }

                $itemDetails = $this->buildItemDetails($order);

                $itemDetailsTotal = collect($itemDetails)->sum(
                    fn (array $item) => $item['price'] * $item['quantity']
                );

                if ($itemDetailsTotal !== $grossAmount) {
                    throw new RuntimeException(
                        'Total item pembayaran tidak sesuai dengan total pesanan.'
                    );
                }

                $customer = $order->user()->firstOrFail();
                $shippingAddress = $order->shipping_address_snapshot;

                $customerDetails = [
                    'first_name' => $shippingAddress['recipient_name'],
                    'email' => $customer->email,
                    'phone' => $shippingAddress['phone'],
                    'shipping_address' => [
                        'first_name' => $shippingAddress['recipient_name'],
                        'phone' => $shippingAddress['phone'],
                        'address' => $shippingAddress['address_line'],
                        'city' => $shippingAddress['city'],
                        'postal_code' => $shippingAddress['postal_code'],
                        'country_code' => 'IDN',
                    ],
                ];

                $params = [
                    'transaction_details' => [
                        'order_id' => $providerOrderId,
                        'gross_amount' => $grossAmount,
                    ],
                    'item_details' => $itemDetails,
                    'customer_details' => $customerDetails,
                ];

                $paymentData = [
                    'provider' => 'midtrans',
                    'provider_order_id' => $providerOrderId,
                    'gross_amount' => $grossAmount,
                    'snap_token' => null,
                    'redirect_url' => null,
                    'status' => 'initializing',
                ];

                if ($existingPayment) {
                    $existingPayment->update($paymentData);
                    $payment = $existingPayment->fresh();
                } else {
                    $payment = $order->payments()->create($paymentData);
                }

                return [
                    'payment' => $payment,
                    'params' => $params,
                ];
            }, 3);

            // Existing payment with Snap token needs no gateway request.
            if ($prepared['params'] === null) {
                return $prepared['payment'];
            }

            // Gateway request is outside the database transaction,
            // but remains protected by the cache lock.
            $snapResponse = $this->snapGateway->createTransaction(
                $prepared['params']
            );

            // Persist gateway response in a separate transaction.

            return DB::transaction(function () use (
                $prepared,
                $snapResponse
            ) {
                // Lock the order first to synchronize with order expiration.
                $order = Order::query()
                    ->whereKey($prepared['payment']->order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $payment = Payment::query()
                    ->whereKey($prepared['payment']->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Do not persist a late Snap response if the order
                // is no longer eligible for payment.
                if (
                    $order->status !== 'pending' ||
                    $order->payment_status !== 'pending' ||
                    ! $order->payment_deadline_at ||
                    $order->payment_deadline_at->isPast()
                ) {
                    return $payment->fresh();
                }

                $payment->snap_token = $snapResponse['token'];
                $payment->redirect_url = $snapResponse['redirect_url'];

                // Preserve terminal payment states applied by webhooks.
                if ($payment->status === 'initializing') {
                    $payment->status = 'pending';
                }

                $payment->save();

                return $payment->fresh();
            }, 3);
        } finally {
            // Release lock whether the process succeeds or fails.
            $lock->release();
        }
    }

    private function configureMidtrans(): void
    {
        $serverKey = config('midtrans.server_key');

        if (! $serverKey) {
            throw new RuntimeException(
                'Midtrans Server Key belum dikonfigurasi.'
            );
        }

        Config::$serverKey = $serverKey;

        Config::$isProduction = config(
            'midtrans.is_production',
            false
        );

        Config::$isSanitized = config(
            'midtrans.is_sanitized',
            true
        );

        Config::$is3ds = config(
            'midtrans.is_3ds',
            true
        );
    }

    private function buildItemDetails(Order $order): array
    {
        $items = [];

        foreach ($order->items as $orderItem) {
            $unitPrice = (int) round(
                (float) $orderItem->unit_price -
                    (float) $orderItem->unit_discount
            );

            $items[] = [
                'id' => $orderItem->sku,
                'price' => $unitPrice,
                'quantity' => $orderItem->quantity,
                'name' => Str::limit(
                    $orderItem->product_name
                        .' - '
                        .$orderItem->size_name
                        .' - '
                        .$orderItem->color_name,
                    50,
                    ''
                ),
            ];
        }

        if ((int) round((float) $order->shipping_cost) > 0) {
            $items[] = [
                'id' => 'SHIPPING',
                'price' => (int) round(
                    (float) $order->shipping_cost
                ),
                'quantity' => 1,
                'name' => 'Shipping Cost',
            ];
        }

        return $items;
    }

    public function __construct(
        private readonly SnapGateway $snapGateway,
    ) {}
}
