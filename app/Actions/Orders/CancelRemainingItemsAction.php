<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use App\Services\OrderStateMachine;
use DomainException;
use Illuminate\Support\Facades\DB;

class CancelRemainingItemsAction
{
    private const ENDPOINT = 'orders.cancel-remaining';

    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    public function execute(
        Order $order,
        ?string $idempotencyKey = null,
        ?int $userId = null,
    ): Order {
        return DB::transaction(function () use ($order, $idempotencyKey, $userId): Order {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = IdempotencyKey::query()
                    ->where('key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $storedOrderId = data_get($existing->response_body, 'data.id');
                    if ($existing->endpoint !== self::ENDPOINT || (int) $storedOrderId !== (int) $lockedOrder->id) {
                        throw new DomainException('Idempotency key sudah digunakan untuk transaksi lain.');
                    }

                    return $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);
                }
            }

            if ($lockedOrder->status !== OrderStatus::PARTIALLY_SHIPPED) {
                throw new DomainException('Hanya order PARTIALLY_SHIPPED yang dapat membatalkan sisa item.');
            }

            $items = OrderItem::query()
                ->where('order_id', $lockedOrder->id)
                ->orderBy('warehouse_id')
                ->orderBy('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $remainingItems = $items->filter(fn (OrderItem $item): bool => $item->qtyUnshipped() > 0);
            if ($remainingItems->isEmpty()) {
                throw new DomainException('Tidak ada sisa item yang dapat dibatalkan.');
            }

            // Lock all warehouse rows in a stable order to avoid multi-warehouse deadlocks.
            $stockRows = WarehouseStock::query()
                ->where(function ($query) use ($remainingItems): void {
                    foreach ($remainingItems as $item) {
                        $query->orWhere(function ($pair) use ($item): void {
                            $pair->where('warehouse_id', $item->warehouse_id)
                                ->where('product_id', $item->product_id);
                        });
                    }
                })
                ->orderBy('warehouse_id')
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (WarehouseStock $stock): string => $stock->warehouse_id.':'.$stock->product_id);

            $creditRelease = 0;

            foreach ($remainingItems as $item) {
                $qtyToCancel = $item->qtyUnshipped();
                $stockKey = $item->warehouse_id.':'.$item->product_id;
                $stock = $stockRows->get($stockKey);

                if (! $stock) {
                    throw new DomainException("Stok gudang tidak ditemukan untuk item #{$item->id}.");
                }

                if ($stock->stock_reserved < $qtyToCancel) {
                    throw new DomainException("Reserved stock tidak mencukupi untuk item #{$item->id}.");
                }

                $stock->stock_reserved -= $qtyToCancel;
                $stock->save();

                $item->qty_cancelled += $qtyToCancel;
                $item->save();

                $creditRelease += $this->discountService->calculateItemCreditReleaseAmount(
                    $lockedOrder,
                    $item,
                    $qtyToCancel,
                );
            }

            // Absorb any proportional-discount/VAT rounding at the final refundable balance.
            $remainingOrderValue = max(0, $lockedOrder->max_refundable - $lockedOrder->refunded_amount);
            $creditRelease = min($creditRelease, $remainingOrderValue);

            if ($creditRelease > 0) {
                $this->creditLedgerService->credit(
                    customer: $lockedOrder->customer,
                    amount: $creditRelease,
                    reference: $lockedOrder,
                    notes: "Cancel remaining items for {$lockedOrder->invoice_no}",
                    userId: $userId,
                );
            }

            // The shipped portion remains valid; only the remaining quantity is cancelled.
            $this->stateMachine->transition($lockedOrder, OrderStatus::COMPLETED);

            $updatedOrder = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

            if ($idempotencyKey !== null) {
                IdempotencyKey::create([
                    'key' => $idempotencyKey,
                    'endpoint' => self::ENDPOINT,
                    'response_status' => 200,
                    'response_body' => ['data' => ['id' => $updatedOrder->id]],
                    'created_at' => now(),
                ]);
            }

            return $updatedOrder;
        });
    }
}
