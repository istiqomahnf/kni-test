<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;

class DiscountAllocationService
{
    /**
     * Hitung nominal refund untuk item tertentu.
     */
    public function calculateItemRefundAmount(Order $order, OrderItem $item, int $refundQty): int
    {
        $netAmount = $this->calculateItemNetAmount($item, $refundQty);

        return $netAmount + (int) round($netAmount * 0.11);
    }

    /**
     * Credit released for cancelled, unshipped quantities includes 11% VAT.
     */
    public function calculateItemCreditReleaseAmount(Order $order, OrderItem $item, int $cancelQty): int
    {
        $netAmount = $this->calculateItemNetAmount($item, $cancelQty);

        return $netAmount + (int) round($netAmount * 0.11);
    }

    private function calculateItemNetAmount(OrderItem $item, int $qty): int
    {
        $grossAmount = $item->unit_price * $qty;
        $proportionalDiscount = (int) round($item->allocated_discount * ($qty / $item->qty_ordered));

        return max(0, $grossAmount - $proportionalDiscount);
    }
}
