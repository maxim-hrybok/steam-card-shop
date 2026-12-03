<?php

namespace App\Message;

final class OrderPaidMessage
{
    public function __construct(
        private string $orderId,
        private string $rawAccessToken,
    ) {
    }

    public function getOrderId(): string
    {
        return $this->orderId;
    }

    public function getRawAccessToken(): string
    {
        return $this->rawAccessToken;
    }
}