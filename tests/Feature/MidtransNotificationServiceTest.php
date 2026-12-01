<?php

use App\Jobs\CreateBiteshipShipmentJob;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingQuote;
use App\Models\Size;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\MidtransNotificationService;
use App\Services\OrderCancellationService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'midtrans.server_key' => 'SB-Mid-server-test-key',
    ]);

    $this->user = User::factory()->create();

    $this->warehouse = Warehouse::create([
        'name' => 'ATELIER Test Warehouse',
        'code' => 'ATL-WH-WEBHOOK',
        'recipient_name' => 'ATELIER Warehouse',
        'phone' => '081234567890',
        'address_line' => 'Jl. Test No. 1',
        'province' => 'Jawa Barat',
        'city' => 'Bandung',
        'postal_code' => '40111',
        'country' => 'Indonesia',
        'is_active' => true,
    ]);

    $category = Category::create([
        'name' => 'Webhook Test Category',
        'slug' => 'webhook-test-category',
        'is_active' => true,
    ]);

    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Webhook Test Product',
        'slug' => 'webhook-test-product',
        'description' => 'Product for webhook testing',
        'price' => 350000,
        'discount_price' => 299000,
        'is_active' => true,
    ]);

    $size = Size::create([
        'name' => 'Webhook M',
        'sort_order' => 1,
        'is_active' => true,
    ]);

    $color = Color::create([
        'name' => 'Webhook Black',
        'hex_code' => '#000000',
        'is_active' => true,
    ]);

    $this->variant = ProductVariant::create([
        'product_id' => $product->id,
        'size_id' => $size->id,
        'color_id' => $color->id,
        'sku' => 'ATL-WEBHOOK-M-BLK',
        'stock_on_hand' => 100,
        'stock_reserved' => 0,
        'is_active' => true,
    ]);

    $this->address = [
        'recipient_name' => 'Test Customer',
        'phone' => '081234567890',
        'address_line' => 'Jl. Test Customer No. 10',
        'province' => 'Jawa Barat',
        'city' => 'Bandung',
        'postal_code' => '40111',
        'country' => 'Indonesia',
    ];
});

function createMidtransWebhookTestPayment($test): array
{

    Queue::fake();

    $warehouse = Warehouse::query()
        ->where('is_active', true)
        ->orderBy('id')
        ->firstOrFail();

    $items = [
        [
            'product_variant_id' => $test->variant->id,
            'quantity' => 2,
        ],
    ];

    $quote = ShippingQuote::create([
        'quote_group_uuid' => (string) Str::uuid(),
        'user_id' => $test->user->id,
        'warehouse_id' => $warehouse->id,
        'origin_snapshot' => [
            'city' => $warehouse->city,
            'province' => $warehouse->province,
            'postal_code' => $warehouse->postal_code,
        ],
        'destination_snapshot' => [
            'postal_code' => $test->address['postal_code'],
        ],
        'items_snapshot' => [
            [
                'variant_id' => $test->variant->id,
                'quantity' => 2,
            ],
        ],
        'courier_code' => 'test',
        'courier_name' => 'Test Courier',
        'shipping_fee' => 0,
        'currency' => 'IDR',
        'expires_at' => now()->addMinutes(15),
    ]);

    $order = app(OrderService::class)->createPendingOrder(
        user: $test->user,
        items: $items,
        shippingAddressSnapshot: $test->address,
        shippingQuoteUuid: $quote->uuid,
    );

    $payment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $order->order_number.'-P-TEST01',
        'gross_amount' => $order->grand_total,
        'status' => 'pending',
    ]);

    return [$order, $payment];
}

function createMidtransWebhookPayload(
    $payment,
    array $overrides = []
): array {
    $payload = array_merge([
        'order_id' => $payment->provider_order_id,
        'status_code' => '200',
        'gross_amount' => number_format(
            (float) $payment->gross_amount,
            2,
            '.',
            ''
        ),
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-TEST-TRANSACTION-001',
        'payment_type' => 'bank_transfer',
        'fraud_status' => 'accept',
    ], $overrides);

    $payload['signature_key'] = hash(
        'sha512',
        $payload['order_id'].
            $payload['status_code'].
            $payload['gross_amount'].
            config('midtrans.server_key')
    );

    return $payload;
}

function assertInvalidMidtransWebhookField(
    $test,
    string $field,
    mixed $value = null,
    bool $missing = false,
): void {
    [$order, $payment] = createMidtransWebhookTestPayment($test);

    $payload = createMidtransWebhookPayload($payment);

    if ($missing) {
        unset($payload[$field]);
    } else {
        $payload[$field] = $value;
    }

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            InvalidArgumentException::class,
            "Field notifikasi {$field} tidak valid."
        );

    expect($payment->fresh()->status)->toBe('pending')
        ->and($order->fresh()->status)->toBe('pending')
        ->and($order->fresh()->payment_status)->toBe('pending');
}

test('valid settlement notification confirms payment and inventory reservation', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('paid')
        ->and($payment->paid_at)->not->toBeNull()
        ->and($order->payment_status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()->first()->status)
        ->toBe('confirmed');
});

test('invalid signature is rejected without changing payment or stock', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment);

    $payload['signature_key'] = 'invalid-signature';

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(InvalidArgumentException::class);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and($order->status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2);
});

test('notification with mismatched gross amount is rejected', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'gross_amount' => '1000.00',
    ]);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(RuntimeException::class);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2);
});

test('duplicate successful notification does not deduct stock twice', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment);

    $service = app(MidtransNotificationService::class);

    $service->handle($payload);
    $service->handle($payload);

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()->where('status', 'confirmed')->count())
        ->toBe(1)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(1);
});

test('late successful payment is recorded without restoring expired stock', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $expiredAt = now()->subMinute();

    $order->update([
        'payment_deadline_at' => $expiredAt,
    ]);

    $order->inventoryReservations()->update([
        'expires_at' => $expiredAt,
    ]);

    app(OrderCancellationService::class)
        ->expirePendingOrder($order->id);

    $payload = createMidtransWebhookPayload($payment);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('paid_late')
        ->and($order->status)->toBe('expired')
        ->and($order->payment_status)->toBe('expired')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()->first()->status)
        ->toBe('expired');

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );
});

test('capture notification with challenge fraud status does not confirm payment', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_status' => 'capture',
        'fraud_status' => 'challenge',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('challenge')
        ->and($order->payment_status)->toBe('pending')
        ->and($order->status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2);

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );
});

test('midtrans webhook endpoint accepts a valid notification', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment);

    $response = $this->postJson(
        route('payments.midtrans.notification'),
        $payload
    );

    $response->assertOk()
        ->assertJson([
            'message' => 'Midtrans notification processed.',
        ]);

    expect($payment->fresh()->status)->toBe('paid')
        ->and($order->fresh()->status)->toBe('processing');
});

test('midtrans webhook endpoint rejects invalid signature', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment);
    $payload['signature_key'] = 'invalid-signature';

    $response = $this->postJson(
        route('payments.midtrans.notification'),
        $payload
    );

    $response->assertForbidden();

    expect($payment->fresh()->status)->toBe('pending')
        ->and($order->fresh()->status)->toBe('pending');
});

test('pending notification does not revert terminal payment statuses', function () {
    $terminalStatuses = [
        'failed',
        'expired',
        'cancelled',
    ];

    foreach ($terminalStatuses as $terminalStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payment->update([
            'status' => $terminalStatus,
        ]);

        $payload = createMidtransWebhookPayload($payment, [
            'status_code' => '201',
            'transaction_status' => 'pending',
            'transaction_id' => 'MIDTRANS-PENDING-'.$terminalStatus,
        ]);

        app(MidtransNotificationService::class)->handle($payload);

        expect($payment->fresh()->status)
            ->toBe($terminalStatus);
    }
});

test('second successful payment is marked duplicate without processing inventory or shipment twice', function () {
    [$order, $firstPayment] = createMidtransWebhookTestPayment($this);

    $service = app(MidtransNotificationService::class);

    // Pembayaran pertama berhasil.
    $firstPayload = createMidtransWebhookPayload($firstPayment);

    $service->handle($firstPayload);

    // Simulasikan pembayaran kedua untuk order yang sama.
    $secondPayment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $order->order_number.'-P-TEST02',
        'gross_amount' => $order->grand_total,
        'status' => 'pending',
    ]);

    $secondPayload = createMidtransWebhookPayload($secondPayment, [
        'transaction_id' => 'MIDTRANS-TEST-TRANSACTION-002',
    ]);

    $service->handle($secondPayload);

    // Webhook pembayaran kedua dikirim ulang.
    $service->handle($secondPayload);

    $order->refresh();
    $firstPayment->refresh();
    $secondPayment->refresh();
    $this->variant->refresh();

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    expect($firstPayment->status)->toBe('paid')
        ->and($secondPayment->status)->toBe('paid_duplicate')
        ->and($order->payment_status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(1)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(1);
});

test('expiration attempt cannot expire an order after successful payment', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Pembayaran berhasil terlebih dahulu.
    app(MidtransNotificationService::class)->handle(
        createMidtransWebhookPayload($payment)
    );

    // Proses expiration mencoba memproses order yang sudah dibayar.
    try {
        app(OrderCancellationService::class)
            ->expirePendingOrder($order->id);
    } catch (RuntimeException) {
        // Order yang sudah dibayar memang tidak boleh di-expire.
    }

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    expect($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and($payment->status)->toBe('paid')
        ->and($this->variant->stock_on_hand)->toBe(98)
        ->and($this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->whereIn('status', ['released', 'expired'])
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(1);
});

test('repeated expiration does not release inventory more than once', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Buat order dan reservasinya sudah melewati batas waktu.
    $order->update([
        'payment_deadline_at' => now()->subMinute(),
    ]);

    $order->inventoryReservations()
        ->where('status', 'active')
        ->update([
            'expires_at' => now()->subMinute(),
        ]);

    $service = app(OrderCancellationService::class);

    // Proses expiration pertama.
    $service->expirePendingOrder($order->id);

    $this->variant->refresh();

    $reservedAfterFirstExpiration = (int) $this->variant->stock_reserved;
    $movementCountAfterFirstExpiration = $this->variant
        ->inventoryMovements()
        ->count();

    // Proses expiration kedua untuk order yang sama.
    $service->expirePendingOrder($order->id);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($order->status)->toBe('expired')
        ->and($order->payment_status)->toBe('expired')
        ->and($payment->status)->toBe('pending')
        ->and($reservedAfterFirstExpiration)->toBe(0)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and($this->variant->inventoryMovements()->count())
        ->toBe($movementCountAfterFirstExpiration)
        ->and($order->inventoryReservations()
            ->where('status', 'expired')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('cancellation attempt cannot cancel an order after successful payment', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Pembayaran berhasil terlebih dahulu.
    app(MidtransNotificationService::class)->handle(
        createMidtransWebhookPayload($payment)
    );

    // Pelanggan mencoba membatalkan order yang sudah dibayar.
    try {
        app(OrderCancellationService::class)
            ->cancelPendingOrder($order->id, $this->user->id);
    } catch (RuntimeException) {
        // Pembatalan memang harus ditolak.
    }

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    expect($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and($payment->status)->toBe('paid')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->whereIn('status', ['released', 'expired'])
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(1);
});

test('cancelling pending order also updates its payment status', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    app(OrderCancellationService::class)
        ->cancelPendingOrder($order->id, $this->user->id);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('cancelled')
        ->and($payment->status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'released')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('repeated cancellation does not release inventory more than once', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $service = app(OrderCancellationService::class);

    // Pembatalan pertama.
    $service->cancelPendingOrder(
        $order->id,
        $this->user->id
    );

    $this->variant->refresh();

    $reservedAfterFirstCancellation = (int) $this->variant->stock_reserved;
    $movementCountAfterFirstCancellation = $this->variant
        ->inventoryMovements()
        ->count();

    // Pembatalan kedua untuk order yang sama.
    $service->cancelPendingOrder(
        $order->id,
        $this->user->id
    );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('cancelled')
        ->and($payment->status)->toBe('pending')
        ->and($order->cancelled_at)->not->toBeNull()
        ->and($reservedAfterFirstCancellation)->toBe(0)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and($this->variant->inventoryMovements()->count())
        ->toBe($movementCountAfterFirstCancellation)
        ->and($order->inventoryReservations()
            ->where('status', 'released')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('midtrans cancel notification updates payment record without changing terminal order', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Order sudah dibatalkan oleh pelanggan.
    app(OrderCancellationService::class)->cancelPendingOrder(
        $order->id,
        $this->user->id
    );

    // Midtrans mengirim notifikasi cancel.
    $payload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'cancel',
        'transaction_id' => 'MIDTRANS-CANCEL-TEST',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('cancelled')
        ->and($payment->status)->toBe('cancelled')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'released')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('midtrans expire notification updates payment record without changing expired order', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Buat order melewati batas pembayaran.
    $order->update([
        'payment_deadline_at' => now()->subMinute(),
    ]);

    $order->inventoryReservations()
        ->where('status', 'active')
        ->update([
            'expires_at' => now()->subMinute(),
        ]);

    // Jalankan expiration terlebih dahulu.
    app(OrderCancellationService::class)
        ->expirePendingOrder($order->id);

    // Midtrans mengirim notifikasi expire.
    $payload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'expire',
        'transaction_id' => 'MIDTRANS-EXPIRE-TEST',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($order->status)->toBe('expired')
        ->and($order->payment_status)->toBe('expired')
        ->and($payment->status)->toBe('expired')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'expired')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('late successful payment after cancellation is recorded without restoring cancelled order inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Pelanggan membatalkan order sebelum pembayaran berhasil.
    app(OrderCancellationService::class)->cancelPendingOrder(
        $order->id,
        $this->user->id
    );

    // Midtrans kemudian mengirim notifikasi settlement.
    $payload = createMidtransWebhookPayload($payment, [
        'transaction_id' => 'MIDTRANS-LATE-AFTER-CANCEL',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );

    expect($payment->status)->toBe('paid_late')
        ->and($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('cancelled')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'released')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);
});

test('repeated late successful payment notification does not change cancelled order inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    // Batalkan order terlebih dahulu.
    app(OrderCancellationService::class)->cancelPendingOrder(
        $order->id,
        $this->user->id
    );

    $service = app(MidtransNotificationService::class);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_id' => 'MIDTRANS-LATE-CANCEL-REPEATED',
    ]);

    // Webhook pertama.
    $service->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    $movementCountAfterFirstNotification = $this->variant
        ->inventoryMovements()
        ->count();

    // Webhook kedua dengan transaksi yang sama.
    $service->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );

    expect($payment->status)->toBe('paid_late')
        ->and($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('cancelled')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($this->variant->inventoryMovements()->count())
        ->toBe($movementCountAfterFirstNotification)
        ->and($order->inventoryReservations()
            ->where('status', 'released')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0);
});

test('denied payment updates payment record without releasing pending order inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'status_code' => '202',
        'transaction_status' => 'deny',
        'transaction_id' => 'MIDTRANS-DENY-TEST',
        'fraud_status' => 'accept',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('failed')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($order->inventoryReservations()
            ->whereIn('status', ['released', 'expired'])
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );
});

test('capture with challenge fraud status does not confirm payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-TEST',
        'fraud_status' => 'challenge',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('challenge')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );
});

test('challenged payment can become successful after settlement notification', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $service = app(MidtransNotificationService::class);

    // Notifikasi pertama: transaksi masih dalam pemeriksaan.
    $challengePayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-SETTLEMENT',
        'fraud_status' => 'challenge',
    ]);

    $service->handle($challengePayload);

    $payment->refresh();

    expect($payment->status)->toBe('challenge');

    // Notifikasi kedua: transaksi berhasil diselesaikan.
    $settlementPayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-CHALLENGE-SETTLEMENT',
    ]);

    $service->handle($settlementPayload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    expect($payment->status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(1);
});

test('repeated settlement after challenge does not process inventory or shipment twice', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $service = app(MidtransNotificationService::class);

    // Transaksi masuk ke status challenge.
    $challengePayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-REPEAT',
        'fraud_status' => 'challenge',
    ]);

    $service->handle($challengePayload);

    // Transaksi kemudian berhasil.
    $settlementPayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-CHALLENGE-REPEAT',
    ]);

    $service->handle($settlementPayload);

    $this->variant->refresh();

    $movementCountAfterSettlement = $this->variant
        ->inventoryMovements()
        ->where('movement_type', 'stock_out')
        ->count();

    // Midtrans mengirim ulang notifikasi settlement yang sama.
    $service->handle($settlementPayload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    Queue::assertPushedTimes(
        CreateBiteshipShipmentJob::class,
        1
    );

    expect($payment->status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and((int) $this->variant->stock_on_hand)->toBe(98)
        ->and((int) $this->variant->stock_reserved)->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe($movementCountAfterSettlement)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(0);
});

test('capture with deny fraud status does not confirm payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CAPTURE-DENY-TEST',
        'fraud_status' => 'deny',
    ]);

    app(MidtransNotificationService::class)->handle($payload);

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('failed')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(
        CreateBiteshipShipmentJob::class
    );
});

test('pending notification does not revert other terminal payment statuses', function () {
    $terminalStatuses = [
        'paid',
        'paid_late',
        'paid_duplicate',
        'refunded',
    ];

    foreach ($terminalStatuses as $terminalStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payment->update([
            'status' => $terminalStatus,
        ]);

        $payload = createMidtransWebhookPayload($payment, [
            'status_code' => '201',
            'transaction_status' => 'pending',
            'transaction_id' => 'MIDTRANS-PENDING-'.$terminalStatus,
        ]);

        app(MidtransNotificationService::class)->handle($payload);

        expect($payment->fresh()->status)
            ->toBe($terminalStatus);
    }
});

test('pending notification does not downgrade challenge payment status', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $challengePayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-TEST',
        'fraud_status' => 'challenge',
    ]);

    app(MidtransNotificationService::class)->handle(
        $challengePayload
    );

    expect($payment->fresh()->status)->toBe('challenge');

    $pendingPayload = createMidtransWebhookPayload($payment, [
        'status_code' => '201',
        'transaction_status' => 'pending',
        'transaction_id' => 'MIDTRANS-CHALLENGE-TEST',
    ]);

    app(MidtransNotificationService::class)->handle(
        $pendingPayload
    );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('challenge')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('challenge payment becomes failed when Midtrans later denies capture', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $challengePayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-THEN-DENY',
        'fraud_status' => 'challenge',
    ]);

    app(MidtransNotificationService::class)->handle(
        $challengePayload
    );

    expect($payment->fresh()->status)->toBe('challenge');

    $denyPayload = createMidtransWebhookPayload($payment, [
        'status_code' => '200',
        'transaction_status' => 'capture',
        'transaction_id' => 'MIDTRANS-CHALLENGE-THEN-DENY',
        'fraud_status' => 'deny',
    ]);

    app(MidtransNotificationService::class)->handle(
        $denyPayload
    );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('failed')
        ->and($payment->fraud_status)->toBe('deny')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook with mismatched gross amount is rejected without changing payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'gross_amount' => number_format(
            ((int) $payment->gross_amount + 10000) / 100,
            2,
            '.',
            ''
        ),
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-WRONG-AMOUNT-TEST',
    ]);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            RuntimeException::class,
            'Nominal notifikasi tidak sesuai dengan payment.'
        );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($payment->transaction_id)->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook with invalid signature is rejected without changing payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-INVALID-SIGNATURE-TEST',
    ]);

    $payload['signature_key'] = str_repeat('0', 128);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            InvalidArgumentException::class,
            'Signature notifikasi Midtrans tidak valid.'
        );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($payment->transaction_id)->toBeNull()
        ->and($payment->notification_payload)->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook with unsupported currency is rejected without changing payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'currency' => 'USD',
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-UNSUPPORTED-CURRENCY-TEST',
    ]);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            InvalidArgumentException::class,
            'Mata uang pembayaran tidak sesuai.'
        );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($payment->transaction_id)->toBeNull()
        ->and($payment->notification_payload)->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook missing required transaction id is rejected without changing payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_status' => 'settlement',
    ]);

    unset($payload['transaction_id']);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            InvalidArgumentException::class,
            'Field notifikasi transaction_id tidak valid.'
        );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($payment->transaction_id)->toBeNull()
        ->and($payment->notification_payload)->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook rejects every missing required field', function () {
    $requiredFields = [
        'order_id',
        'status_code',
        'gross_amount',
        'transaction_status',
        'transaction_id',
        'signature_key',
    ];

    foreach ($requiredFields as $field) {
        assertInvalidMidtransWebhookField($this, $field, missing: true);
    }
});

test('webhook rejects empty whitespace and non-scalar required field values', function () {
    $requiredFields = [
        'order_id',
        'status_code',
        'gross_amount',
        'transaction_status',
        'transaction_id',
        'signature_key',
    ];

    $invalidValues = [
        '',
        '   ',
        null,
        [],
    ];

    foreach ($requiredFields as $field) {
        foreach ($invalidValues as $invalidValue) {
            assertInvalidMidtransWebhookField($this, $field, $invalidValue);
        }
    }
});

test('webhook with non numeric gross amount is rejected without changing payment or inventory', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'gross_amount' => 'invalid-amount',
        'transaction_status' => 'settlement',
        'transaction_id' => 'MIDTRANS-INVALID-AMOUNT-TEST',
    ]);

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->toThrow(
            InvalidArgumentException::class,
            'Nominal pembayaran tidak valid.'
        );

    $order->refresh();
    $payment->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('pending')
        ->and($payment->transaction_id)->toBeNull()
        ->and($payment->notification_payload)->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('pending')
        ->and((int) $this->variant->stock_on_hand)->toBe(100)
        ->and((int) $this->variant->stock_reserved)->toBe(2)
        ->and($order->inventoryReservations()
            ->where('status', 'active')
            ->count())->toBe(1)
        ->and($order->inventoryReservations()
            ->where('status', 'confirmed')
            ->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe(0);

    Queue::assertNotPushed(CreateBiteshipShipmentJob::class);
});

test('webhook with non scalar currency is rejected safely', function () {
    $invalidCurrencies = [
        [],
        ['IDR'],
    ];

    foreach ($invalidCurrencies as $currency) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'settlement',
            'transaction_id' => 'MIDTRANS-INVALID-CURRENCY-TEST',
            'currency' => $currency,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects gross amount with unsupported numeric formats', function () {
    $invalidAmounts = [
        '1e3',
        '+100.00',
        '-100.00',
        '100.000',
    ];

    foreach ($invalidAmounts as $amount) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'gross_amount' => $amount,
            'transaction_status' => 'settlement',
            'transaction_id' => 'MIDTRANS-INVALID-FORMAT-TEST',
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects invalid status code formats', function () {
    $invalidStatusCodes = [
        'abc',
        '200.0',
        '2e2',
        '+200',
        '-200',
        ' 200 ',
    ];

    foreach ($invalidStatusCodes as $statusCode) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'status_code' => $statusCode,
            'transaction_status' => 'settlement',
            'transaction_id' => 'MIDTRANS-INVALID-STATUS-CODE-TEST',
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects transaction id containing control characters', function () {
    $invalidTransactionIds = [
        "MIDTRANS-TEST\nINJECTED",
        "MIDTRANS-TEST\rINJECTED",
        "MIDTRANS-TEST\tINJECTED",
    ];

    foreach ($invalidTransactionIds as $transactionId) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'settlement',
            'transaction_id' => $transactionId,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects malformed signature key format', function () {
    $invalidSignatureKeys = [
        'short-signature',
        str_repeat('a', 127),
        str_repeat('a', 128).'a',
        str_repeat('g', 128),
        str_repeat('a', 127).' ',
    ];

    foreach ($invalidSignatureKeys as $signatureKey) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        // Generate payload dengan signature valid terlebih dahulu.
        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'settlement',
        ]);

        // Override setelah helper selesai menghitung signature.
        $payload['signature_key'] = $signatureKey;

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects unsupported transaction status', function () {
    $invalidTransactionStatuses = [
        'settlemant',
        'unknown',
        'processing',
        'SETTLEMENT_INVALID',
    ];

    foreach ($invalidTransactionStatuses as $transactionStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => $transactionStatus,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects unsupported fraud status on capture', function () {
    $invalidFraudStatuses = [
        'challange',
        'unknown',
        'approved',
        'invalid',
    ];

    foreach ($invalidFraudStatuses as $fraudStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'capture',
            'fraud_status' => $fraudStatus,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects transaction status containing surrounding whitespace', function () {
    $invalidTransactionStatuses = [
        ' settlement',
        'settlement ',
        ' settlement ',
        "\tsettlement",
        "settlement\n",
    ];

    foreach ($invalidTransactionStatuses as $transactionStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => $transactionStatus,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects fraud status containing surrounding whitespace on capture', function () {
    $invalidFraudStatuses = [
        ' accept',
        'accept ',
        ' accept ',
        "\taccept",
        "accept\n",
    ];

    foreach ($invalidFraudStatuses as $fraudStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'capture',
            'fraud_status' => $fraudStatus,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects order id containing control characters', function () {
    $invalidOrderIds = [
        "MIDTRANS-TEST\nINJECTED",
        "MIDTRANS-TEST\rINJECTED",
        "MIDTRANS-TEST\tINJECTED",
        "MIDTRANS-TEST\x00INJECTED",
    ];

    foreach ($invalidOrderIds as $orderId) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'order_id' => $orderId,
            'transaction_status' => 'settlement',
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects order id containing surrounding whitespace', function () {
    $invalidOrderIds = [
        ' MIDTRANS-TEST',
        'MIDTRANS-TEST ',
        ' MIDTRANS-TEST ',
        "\tMIDTRANS-TEST",
        "MIDTRANS-TEST\n",
    ];

    foreach ($invalidOrderIds as $orderId) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'order_id' => $orderId,
            'transaction_status' => 'settlement',
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook rejects unsupported optional fraud status', function () {
    $invalidFraudStatuses = [
        'unknown',
        'approved',
        'challange',
        '',
    ];

    foreach ($invalidFraudStatuses as $fraudStatus) {
        [$order, $payment] = createMidtransWebhookTestPayment($this);

        $payload = createMidtransWebhookPayload($payment, [
            'transaction_status' => 'settlement',
            'fraud_status' => $fraudStatus,
        ]);

        expect(fn () => app(MidtransNotificationService::class)->handle($payload))
            ->toThrow(InvalidArgumentException::class);

        expect($payment->fresh()->status)->toBe('pending')
            ->and($payment->fresh()->transaction_id)->toBeNull()
            ->and($order->fresh()->status)->toBe('pending')
            ->and($order->fresh()->payment_status)->toBe('pending');
    }
});

test('webhook gracefully ignores unknown payload fields', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_status' => 'settlement',
    ]);

    // Simulasi penambahan field baru oleh Midtrans.
    $payload['new_provider_field'] = 'new-value';
    $payload['additional_info'] = [
        'source' => 'provider',
        'version' => 2,
    ];
    $payload['new_nested_field'] = [
        'metadata' => [
            'key' => 'value',
        ],
    ];

    expect(fn () => app(MidtransNotificationService::class)->handle($payload))
        ->not->toThrow(Throwable::class);

    expect($payment->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->transaction_status)->toBe('settlement')
        ->and($order->fresh()->status)->toBe('processing')
        ->and($order->fresh()->payment_status)->toBe('paid');
});

test('repeated settlement with unknown payload fields remains idempotent', function () {
    [$order, $payment] = createMidtransWebhookTestPayment($this);

    $payload = createMidtransWebhookPayload($payment, [
        'transaction_status' => 'settlement',
    ]);

    $payload['new_provider_field'] = 'future-value';
    $payload['additional_info'] = [
        'source' => 'provider',
        'version' => 2,
    ];

    $service = app(MidtransNotificationService::class);

    $stockOutCountBefore = $this->variant
        ->inventoryMovements()
        ->where('movement_type', 'stock_out')
        ->count();

    // Settlement pertama.
    $service->handle($payload);

    $payment->refresh();
    $order->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and($this->variant->stock_on_hand)->toBe(98)
        ->and($this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()->where('status', 'confirmed')->count())->toBe(1)
        ->and($order->inventoryReservations()->where('status', 'active')->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe($stockOutCountBefore + 1);

    $stockOutCountAfterFirstSettlement = $this->variant
        ->inventoryMovements()
        ->where('movement_type', 'stock_out')
        ->count();

    // Webhook settlement yang sama dikirim kembali.
    $service->handle($payload);

    $payment->refresh();
    $order->refresh();
    $this->variant->refresh();

    expect($payment->status)->toBe('paid')
        ->and($order->status)->toBe('processing')
        ->and($order->payment_status)->toBe('paid')
        ->and($this->variant->stock_on_hand)->toBe(98)
        ->and($this->variant->stock_reserved)->toBe(0)
        ->and($order->inventoryReservations()->where('status', 'confirmed')->count())->toBe(1)
        ->and($order->inventoryReservations()->where('status', 'active')->count())->toBe(0)
        ->and($this->variant->inventoryMovements()
            ->where('movement_type', 'stock_out')
            ->count())->toBe($stockOutCountAfterFirstSettlement);
});
