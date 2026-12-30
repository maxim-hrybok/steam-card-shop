<?php

namespace App\Message;

final class ReleaseExpiredReservationMessage
{
    public function __construct(
        private string $orderId,
    ) {
    }

    public function getOrderId(): string
    {
        return $this->orderId;
    }
}