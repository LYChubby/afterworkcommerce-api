<?php

namespace App\Contracts;

interface SnapGateway
{
    /**
     * Create a Snap transaction through Midtrans.
     *
     * @return array{
     *     token: string,
     *     redirect_url: string
     * }
     */
    public function createTransaction(array $params): array;
}
