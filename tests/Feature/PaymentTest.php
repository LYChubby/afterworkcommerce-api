<?php

use App\Contracts\SnapGateway;
use App\Models\Category;
use App\Models\Color;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingQuote;
use App\Models\Size;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\MidtransService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'midtrans.server_key' => 'SB-Mid-server-test-key',
        'midtrans.is_production' => false,
        'midtrans.is_sanitized' => true,
        'midtrans.is_3ds' => true,
    ]);

    $this->user = User::factory()->create();

    $this->warehouse = Warehouse::create([
        'name' => 'Payment Test Warehouse',
        'code' => 'ATL-WH-PAYMENT',
        'recipient_name' => 'Payment Warehouse',
        'phone' => '081234567890',
        'address_line' => 'Jl. Test No. 1',
        'province' => 'Jawa Barat',
        'city' => 'Bandung',
        'postal_code' => '40111',
        'country' => 'Indonesia',
        'is_active' => true,
    ]);

    $category = Category::create([
        'name' => 'Payment Test Category',
        'slug' => 'payment-test-category',
        'is_active' => true,
    ]);

    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Payment Test Product',
        'slug' => 'payment-test-product',
        'description' => 'Product for payment testing',
        'price' => 350000,
        'discount_price' => 299000,
        'is_active' => true,
    ]);

    $size = Size::create([
        'name' => 'Payment M',
        'sort_order' => 1,
        'is_active' => true,
    ]);

    $color = Color::create([
        'name' => 'Payment Black',
        'hex_code' => '#000000',
        'is_active' => true,
    ]);

    $this->variant = ProductVariant::create([
        'product_id' => $product->id,
        'size_id' => $size->id,
        'color_id' => $color->id,
        'sku' => 'ATL-PAYMENT-M-BLK',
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

/**
 * Create a pending order with a valid shipping quote.
 */
function createPendingPaymentTestOrder($test): Order
{
    $items = [
        [
            'product_variant_id' => $test->variant->id,
            'quantity' => 2,
        ],
    ];

    $quote = ShippingQuote::create([
        'quote_group_uuid' => (string) Str::uuid(),
        'user_id' => $test->user->id,
        'warehouse_id' => $test->warehouse->id,
        'origin_snapshot' => [
            'city' => $test->warehouse->city,
            'province' => $test->warehouse->province,
            'postal_code' => $test->warehouse->postal_code,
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

    return app(OrderService::class)->createPendingOrder(
        user: $test->user,
        items: $items,
        shippingAddressSnapshot: $test->address,
        shippingQuoteUuid: $quote->uuid,
    );
}

test('creates a pending payment for a valid pending order', function () {
    $order = createPendingPaymentTestOrder($this);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->andReturn([
            'token' => 'mock-snap-token',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/mock',
        ]);

    app()->instance(SnapGateway::class, $snapGateway);

    $payment = app(MidtransService::class)->createPayment(
        $this->user,
        $order->id,
    );

    expect($payment->exists)->toBeTrue()
        ->and($payment->order_id)->toBe($order->id)
        ->and($payment->provider)->toBe('midtrans')
        ->and($payment->status)->toBe('pending')
        ->and($payment->snap_token)->toBe('mock-snap-token')
        ->and($payment->redirect_url)
        ->toBe('https://app.sandbox.midtrans.com/snap/mock')
        ->and((float) $payment->gross_amount)
        ->toBe((float) $order->grand_total);

    $this->assertDatabaseHas('payments', [
        'id' => $payment->id,
        'order_id' => $order->id,
        'provider' => 'midtrans',
        'status' => 'pending',
        'snap_token' => 'mock-snap-token',
    ]);
});

test('reuses existing pending payment when payment is retried', function () {
    $order = createPendingPaymentTestOrder($this);

    $existingPayment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $order->order_number.'-P-EXIST01',
        'gross_amount' => $order->grand_total,
        'status' => 'pending',
        'snap_token' => 'existing-snap-token',
        'redirect_url' => 'https://app.sandbox.midtrans.com/snap/existing',
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    // Retry must not call Midtrans again.
    $snapGateway
        ->shouldReceive('createTransaction')
        ->never();

    app()->instance(SnapGateway::class, $snapGateway);

    $retriedPayment = app(MidtransService::class)->createPayment(
        $this->user,
        $order->id,
    );

    expect($retriedPayment->id)->toBe($existingPayment->id)
        ->and($retriedPayment->uuid)->toBe($existingPayment->uuid)
        ->and($retriedPayment->snap_token)->toBe('existing-snap-token')
        ->and($retriedPayment->redirect_url)
        ->toBe('https://app.sandbox.midtrans.com/snap/existing');

    expect($order->payments()->count())->toBe(1);

    $this->assertDatabaseCount('payments', 1);

    $this->assertDatabaseHas('payments', [
        'id' => $existingPayment->id,
        'order_id' => $order->id,
        'provider_order_id' => $order->order_number.'-P-EXIST01',
        'status' => 'pending',
        'snap_token' => 'existing-snap-token',
    ]);
});

test('retries existing pending payment without snap token', function () {
    $order = createPendingPaymentTestOrder($this);

    $existingPayment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $order->order_number.'-P-EXIST02',
        'gross_amount' => $order->grand_total,
        'status' => 'pending',
        'snap_token' => null,
        'redirect_url' => null,
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->withArgs(function (array $params) use ($existingPayment) {
            return $params['transaction_details']['order_id']
                === $existingPayment->provider_order_id;
        })
        ->andReturn([
            'token' => 'recovered-snap-token',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/recovered',
        ]);

    app()->instance(SnapGateway::class, $snapGateway);

    $retriedPayment = app(MidtransService::class)->createPayment(
        $this->user,
        $order->id,
    );

    expect($retriedPayment->id)->toBe($existingPayment->id)
        ->and($retriedPayment->provider_order_id)
        ->toBe($existingPayment->provider_order_id)
        ->and($retriedPayment->snap_token)->toBe('recovered-snap-token')
        ->and($retriedPayment->redirect_url)
        ->toBe('https://app.sandbox.midtrans.com/snap/recovered');

    expect($order->payments()->count())->toBe(1);

    $this->assertDatabaseHas('payments', [
        'id' => $existingPayment->id,
        'provider_order_id' => $existingPayment->provider_order_id,
        'status' => 'pending',
        'snap_token' => 'recovered-snap-token',
    ]);
});

test('rejects payment initialization after payment deadline', function () {
    $order = createPendingPaymentTestOrder($this);

    $order->update([
        'payment_deadline_at' => now()->subMinute(),
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->never();

    $service = new MidtransService($snapGateway);

    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(RuntimeException::class);

    expect($order->payments()->count())->toBe(0);
});

test('rejects payment initialization for an already paid order', function () {
    $order = createPendingPaymentTestOrder($this);

    $order->update([
        'payment_status' => 'paid',
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->never();

    $service = new MidtransService($snapGateway);

    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(RuntimeException::class);

    expect($order->payments()->count())->toBe(0);
});

test('rejects payment initialization for a cancelled order', function () {
    $order = createPendingPaymentTestOrder($this);

    $order->update([
        'status' => 'cancelled',
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->never();

    $service = new MidtransService($snapGateway);

    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(RuntimeException::class);

    expect($order->payments()->count())->toBe(0);
});

test('rejects duplicate initialization while payment is initializing', function () {
    $order = createPendingPaymentTestOrder($this);

    $payment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $order->order_number.'-P-INIT123',
        'gross_amount' => $order->grand_total,
        'status' => 'initializing',
        'snap_token' => null,
        'redirect_url' => null,
    ]);

    $lockKey = 'midtrans-payment-init:order:'.$order->id;

    $lock = Cache::lock($lockKey, 180);

    expect($lock->get())->toBeTrue();

    try {
        $snapGateway = Mockery::mock(SnapGateway::class);

        $snapGateway
            ->shouldReceive('createTransaction')
            ->never();

        $service = new MidtransService($snapGateway);

        expect(fn () => $service->createPayment(
            $this->user,
            $order->id
        ))->toThrow(RuntimeException::class);

        expect($payment->fresh()->status)->toBe('initializing');
        expect($order->payments()->count())->toBe(1);
    } finally {
        $lock->release();
    }
});

test('calls Snap gateway outside its database transaction', function () {
    $order = createPendingPaymentTestOrder($this);

    // RefreshDatabase may wrap the entire test in an outer transaction.
    $transactionLevelBefore = DB::transactionLevel();

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->withArgs(function (array $params) use ($transactionLevelBefore) {
            // The service transaction must already have ended.
            expect(DB::transactionLevel())
                ->toBe($transactionLevelBefore);

            $payment = Payment::query()
                ->where(
                    'provider_order_id',
                    $params['transaction_details']['order_id']
                )
                ->first();

            expect($payment)->not->toBeNull();
            expect($payment->status)->toBe('initializing');
            expect($payment->snap_token)->toBeNull();

            return true;
        })
        ->andReturn([
            'token' => 'outside-transaction-token',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/outside',
        ]);

    $service = new MidtransService($snapGateway);

    $payment = $service->createPayment(
        $this->user,
        $order->id
    );

    expect(DB::transactionLevel())
        ->toBe($transactionLevelBefore);

    expect($payment->status)->toBe('pending');
    expect($payment->snap_token)->toBe('outside-transaction-token');
    expect($payment->redirect_url)
        ->toBe('https://app.sandbox.midtrans.com/snap/outside');
});

test('keeps payment initializing when Snap gateway fails', function () {
    $order = createPendingPaymentTestOrder($this);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->andThrow(new RuntimeException('Gateway unavailable'));

    $service = new MidtransService($snapGateway);

    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(
        RuntimeException::class,
        'Gateway unavailable'
    );

    $payment = $order->payments()
        ->where('provider', 'midtrans')
        ->latest('id')
        ->first();

    expect($payment)->not->toBeNull();
    expect($payment->status)->toBe('initializing');
    expect($payment->snap_token)->toBeNull();
    expect($payment->redirect_url)->toBeNull();

    expect($order->payments()->count())->toBe(1);
});

test('rejects payment initialization when another request holds the lock', function () {
    $order = createPendingPaymentTestOrder($this);

    $lockKey = 'midtrans-payment-init:order:'.$order->id;

    $lock = Cache::lock($lockKey, 180);

    expect($lock->get())->toBeTrue();

    try {
        $snapGateway = Mockery::mock(SnapGateway::class);

        $snapGateway
            ->shouldReceive('createTransaction')
            ->never();

        $service = new MidtransService($snapGateway);

        expect(fn () => $service->createPayment(
            $this->user,
            $order->id
        ))->toThrow(RuntimeException::class);

        expect($order->payments()->count())->toBe(0);
    } finally {
        $lock->release();
    }
});

test('recovers an existing initializing payment using the same provider order id', function () {
    $order = createPendingPaymentTestOrder($this);

    $providerOrderId = $order->order_number.'-P-REC123';

    $payment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $providerOrderId,
        'gross_amount' => $order->grand_total,
        'status' => 'initializing',
        'snap_token' => null,
        'redirect_url' => null,
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->with(Mockery::on(function (array $params) use ($providerOrderId) {
            return $params['transaction_details']['order_id']
                === $providerOrderId;
        }))
        ->andReturn([
            'token' => 'recovered-snap-token',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/recovered',
        ]);

    $service = new MidtransService($snapGateway);

    $result = $service->createPayment(
        $this->user,
        $order->id
    );

    expect($result->id)->toBe($payment->id)
        ->and($result->provider_order_id)->toBe($providerOrderId)
        ->and($result->status)->toBe('pending')
        ->and($result->snap_token)->toBe('recovered-snap-token')
        ->and($result->redirect_url)->toBe(
            'https://app.sandbox.midtrans.com/snap/v2/vtweb/recovered'
        )
        ->and($order->payments()->count())->toBe(1);
});

test('keeps initializing payment and reuses provider order id when recovery fails repeatedly', function () {
    $order = createPendingPaymentTestOrder($this);

    $providerOrderId = $order->order_number.'-P-FAIL123';

    $payment = $order->payments()->create([
        'provider' => 'midtrans',
        'provider_order_id' => $providerOrderId,
        'gross_amount' => $order->grand_total,
        'status' => 'initializing',
        'snap_token' => null,
        'redirect_url' => null,
    ]);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->twice()
        ->with(Mockery::on(function (array $params) use ($providerOrderId) {
            return $params['transaction_details']['order_id']
                === $providerOrderId;
        }))
        ->andThrow(new RuntimeException('Gateway unavailable'));

    $service = new MidtransService($snapGateway);

    // First recovery attempt fails.
    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(RuntimeException::class, 'Gateway unavailable');

    $paymentAfterFirstAttempt = $payment->fresh();

    expect($paymentAfterFirstAttempt->status)->toBe('initializing')
        ->and($paymentAfterFirstAttempt->provider_order_id)->toBe($providerOrderId)
        ->and($paymentAfterFirstAttempt->snap_token)->toBeNull()
        ->and($paymentAfterFirstAttempt->redirect_url)->toBeNull();

    // Second recovery attempt must reuse the same payment and provider order ID.
    expect(fn () => $service->createPayment(
        $this->user,
        $order->id
    ))->toThrow(RuntimeException::class, 'Gateway unavailable');

    $paymentAfterSecondAttempt = $payment->fresh();

    expect($paymentAfterSecondAttempt->status)->toBe('initializing')
        ->and($paymentAfterSecondAttempt->provider_order_id)->toBe($providerOrderId)
        ->and($paymentAfterSecondAttempt->snap_token)->toBeNull()
        ->and($paymentAfterSecondAttempt->redirect_url)->toBeNull()
        ->and($order->payments()->count())->toBe(1);
});

test('does not overwrite paid payment status when webhook updates during Snap initialization', function () {
    $order = createPendingPaymentTestOrder($this);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->andReturnUsing(function (array $params) {
            // Simulate webhook updating payment while Snap is in progress.
            $payment = Payment::query()
                ->where('provider_order_id', $params['transaction_details']['order_id'])
                ->firstOrFail();

            $payment->status = 'paid';
            $payment->save();

            return [
                'token' => 'race-condition-snap-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/race-condition',
            ];
        });

    $service = new MidtransService($snapGateway);

    $result = $service->createPayment(
        $this->user,
        $order->id
    );

    expect($result->status)->toBe('paid')
        ->and($result->snap_token)->toBe('race-condition-snap-token')
        ->and($result->redirect_url)->toBe(
            'https://app.sandbox.midtrans.com/snap/v2/vtweb/race-condition'
        )
        ->and($order->payments()->count())->toBe(1);
});

test('preserves terminal payment statuses when Snap response arrives late', function () {
    foreach (['failed', 'expired', 'cancelled'] as $terminalStatus) {
        $order = createPendingPaymentTestOrder($this);

        $snapGateway = Mockery::mock(SnapGateway::class);

        $snapGateway
            ->shouldReceive('createTransaction')
            ->once()
            ->andReturnUsing(function (array $params) use ($terminalStatus) {
                $payment = Payment::query()
                    ->where(
                        'provider_order_id',
                        $params['transaction_details']['order_id']
                    )
                    ->firstOrFail();

                $payment->status = $terminalStatus;
                $payment->save();

                return [
                    'token' => 'late-snap-token-'.$terminalStatus,
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/'.$terminalStatus,
                ];
            });

        $service = new MidtransService($snapGateway);

        $result = $service->createPayment(
            $this->user,
            $order->id
        );

        expect($result->status)->toBe($terminalStatus)
            ->and($result->snap_token)->toBe('late-snap-token-'.$terminalStatus)
            ->and($result->redirect_url)->toBe(
                'https://app.sandbox.midtrans.com/snap/v2/vtweb/'.$terminalStatus
            )
            ->and($order->payments()->count())->toBe(1);
    }
});

test('does not revert expired order and payment when Snap response arrives late', function () {
    $order = createPendingPaymentTestOrder($this);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->andReturnUsing(function (array $params) use ($order) {
            $payment = Payment::query()
                ->where(
                    'provider_order_id',
                    $params['transaction_details']['order_id']
                )
                ->firstOrFail();

            // Simulate ExpirePendingOrderJob while Snap is in progress.
            $order->refresh();
            $order->status = 'cancelled';
            $order->payment_status = 'expired';
            $order->save();

            $payment->status = 'expired';
            $payment->save();

            return [
                'token' => 'late-expired-snap-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/expired',
            ];
        });

    $service = new MidtransService($snapGateway);

    $result = $service->createPayment(
        $this->user,
        $order->id
    );

    $order->refresh();

    expect($order->status)->toBe('cancelled')
        ->and($order->payment_status)->toBe('expired')
        ->and($result->status)->toBe('expired')
        ->and($order->payments()->count())->toBe(1);
});

test('does not persist Snap response when order expires during initialization', function () {
    $order = createPendingPaymentTestOrder($this);

    $snapGateway = Mockery::mock(SnapGateway::class);

    $snapGateway
        ->shouldReceive('createTransaction')
        ->once()
        ->andReturnUsing(function (array $params) use ($order) {
            $payment = Payment::query()
                ->where(
                    'provider_order_id',
                    $params['transaction_details']['order_id']
                )
                ->firstOrFail();

            $order->refresh();
            $order->status = 'cancelled';
            $order->payment_status = 'expired';
            $order->save();

            $payment->status = 'expired';
            $payment->save();

            return [
                'token' => 'must-not-be-saved',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/expired',
            ];
        });

    $service = new MidtransService($snapGateway);

    $result = $service->createPayment(
        $this->user,
        $order->id
    );

    expect($result->status)->toBe('expired')
        ->and($result->snap_token)->toBeNull()
        ->and($result->redirect_url)->toBeNull()
        ->and($order->payments()->count())->toBe(1);
});
