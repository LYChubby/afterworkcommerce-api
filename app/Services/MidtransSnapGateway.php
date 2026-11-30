<?php

namespace App\Services;

use App\Contracts\SnapGateway;
use Midtrans\Snap;
use RuntimeException;

class MidtransSnapGateway implements SnapGateway
{
    public function createTransaction(array $params): array
    {
        $response = Snap::createTransaction($params);

        $token = $response->token ?? null;
        $redirectUrl = $response->redirect_url ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException(
                'Midtrans tidak mengembalikan Snap token yang valid.'
            );
        }

        if (! is_string($redirectUrl) || $redirectUrl === '') {
            throw new RuntimeException(
                'Midtrans tidak mengembalikan redirect URL yang valid.'
            );
        }

        return [
            'token' => $token,
            'redirect_url' => $redirectUrl,
        ];
    }
}
