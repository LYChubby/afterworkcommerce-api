<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    /**
     * Mengambil detail order milik pelanggan yang login.
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        // Pastikan order merupakan milik pelanggan yang login.
        abort_unless(
            (int) $order->user_id === (int) $user->id,
            404
        );

        // Ambil seluruh item order menggunakan eager loading.
        $order->load('items');

        return ApiResponse::success(
            data: new OrderResource($order),
            message: 'Detail order berhasil diambil.',
        );
    }
}
