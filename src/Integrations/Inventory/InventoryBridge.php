<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Integrations\Inventory;

use Closure;
use DomainException;
use Illuminate\Support\Collection;
use Obelaw\Ium\Facades\Ium;
use Obelaw\Ium\Inventory\Data\IssueStockLineData;
use Obelaw\Ium\Inventory\Data\IssueStockRequestData;
use Obelaw\Ium\Inventory\Data\ReceiveStockData;
use Obelaw\Ium\Inventory\Events\StockIssueRequested;
use Obelaw\Ium\Inventory\Events\StockReceiptRequested;
use Obelaw\Ium\Inventory\Models\StockLevel;
use Obelaw\Ium\Inventory\Models\Warehouse;
use Obelaw\Ium\Sales\Enums\RmaDisposition;
use Obelaw\Ium\Sales\Enums\SalesConfigEnum;
use Obelaw\Ium\Sales\Enums\StockStatus;
use Obelaw\Ium\Sales\Events\FulfillmentStockIssued;
use Obelaw\Ium\Sales\Events\ReturnedGoodsRestocked;
use Obelaw\Ium\Sales\Models\FulfillmentBatch;
use Obelaw\Ium\Sales\Models\FulfillmentBatchLine;
use Obelaw\Ium\Sales\Models\ReturnMerchandiseAuthorization;
use Obelaw\Ium\Sales\Models\RmaLine;
use Throwable;

/**
 * Takes shipped goods out of the stock, and puts good returns back at the cost they left with.
 *
 * Only products the stock knows are sent. The inventory answers later, so a shipment is never held
 * up: a refusal stays on it with its reason, and can be sent again.
 */
class InventoryBridge
{
    public const SHIPMENT = 'sales_fulfillment';

    public const RETURN = 'sales_return_line';

    /** @var array<string, Closure(string): ?array{sku: string, batch: string, available: bool}> */
    private static array $serials = [];

    /**
     * Let a module that numbers its own goods say which lot a serial number belongs to.
     *
     * @param Closure(string): ?array{sku: string, batch: string, available: bool} $resolver
     */
    public static function resolveSerialsUsing(string $name, Closure $resolver): void
    {
        self::$serials[$name] = $resolver;
    }

    public static function isAvailable(): bool
    {
        if (in_array(ium_config(SalesConfigEnum::InventoryEnabled, 'auto'), [false, 'disabled', 0, '0'], true) || ! class_exists(StockIssueRequested::class)) {
            return false;
        }

        try {
            $level = new StockLevel();

            return $level->getConnection()->getSchemaBuilder()->hasTable($level->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    public function shipped(FulfillmentBatch $batch): void
    {
        if (! self::isAvailable()) {
            return;
        }

        $lines = $this->stockedLines($batch);
        if ($lines->isEmpty()) {
            return;
        }

        $batch->update(['stock_status' => StockStatus::Pending, 'stock_failure_reason' => null]);
        $warehouseId = Warehouse::query()->where('code', $batch->sourcing_node_id)->value('id');

        $left = $lines
            ->groupBy(static fn (FulfillmentBatchLine $line): string => $line->orderLine->sku)
            ->map(static fn (Collection $lines): float => (float) $lines->sum('quantity'))
            ->all();
        $issue = [];
        // Numbered goods leave from their own lots, the rest from the oldest ones
        foreach ($this->lotsOfSerials($batch->metadata['serial_numbers'] ?? [], true) as [$sku, $lot, $count]) {
            if (($left[$sku] ?? 0.0) < $count) {
                throw new DomainException(sprintf('There are more serial numbers of [%s] than this shipment holds.', $sku));
            }
            $left[$sku] -= $count;
            $issue[] = [$sku, (float) $count, $lot];
        }
        foreach ($left as $sku => $quantity) {
            if ($quantity > 0.00001) {
                $issue[] = [(string) $sku, $quantity, null];
            }
        }

        event(new StockIssueRequested(new IssueStockRequestData(
            lines: array_map(static fn (array $line): IssueStockLineData => new IssueStockLineData(
                sku: $line[0],
                quantity: $line[1],
                warehouseId: $warehouseId === null ? null : (int) $warehouseId,
                batchNumber: $line[2],
            ), $issue),
            referenceType: self::SHIPMENT,
            referenceId: (string) $batch->id,
            referenceDoc: $batch->order?->order_number,
        )));
    }

    public function retryShipment(FulfillmentBatch $batch): FulfillmentBatch
    {
        if ($batch->stock_status === StockStatus::Failed) {
            $this->shipped($batch);
        }

        return $batch->refresh();
    }

    public function received(ReturnMerchandiseAuthorization $rma): void
    {
        if (self::isAvailable()) {
            $rma->loadMissing('lines.orderLine')->lines->each(fn (RmaLine $line) => $this->restock($line));
        }
    }

    /**
     * Send a refused return again, to another place if one is given.
     */
    public function retryReturn(RmaLine $line, ?int $destinationBinId = null): RmaLine
    {
        if ($line->stock_status === StockStatus::Failed) {
            $line->update(['destination_bin_id' => $destinationBinId ?? $line->destination_bin_id]);
            $this->restock($line);
        }

        return $line->refresh();
    }

    /**
     * @param array<int, object> $issued IssuedStockLine of the inventory
     */
    public function issued(string $batchId, array $issued): void
    {
        Ium::connection()->transaction(function () use ($batchId, $issued): void {
            $batch = FulfillmentBatch::query()->lockForUpdate()->find($batchId);
            if ($batch === null || $batch->stock_status === StockStatus::Done) {
                return;
            }

            $lots = [];
            foreach ($issued as $line) {
                $lots[$line->sku] = $line->batches;
            }

            foreach ($this->stockedLines($batch) as $line) {
                $sku = $line->orderLine->sku;
                [$taken, $lots[$sku]] = $this->take($lots[$sku] ?? [], (float) $line->quantity);
                $line->update(['stock_lots' => $taken, 'cost' => $this->costOf($taken, (float) $line->quantity)]);
            }

            $batch->update(['stock_status' => StockStatus::Done, 'stock_failure_reason' => null]);
            Ium::connection()->afterCommit(static fn () => event(new FulfillmentStockIssued($batch->load('lines.orderLine', 'order'))));
        });
    }

    public function restocked(string $lineReference): void
    {
        Ium::connection()->transaction(function () use ($lineReference): void {
            [$lineId, $part] = array_map('intval', explode('-', $lineReference . '-0'));
            $line = RmaLine::query()->lockForUpdate()->find($lineId);
            if ($line === null || $line->stock_status === StockStatus::Done) {
                return;
            }

            $lots = $line->stock_lots ?? [];
            if (isset($lots[$part])) {
                $lots[$part]['received'] = true;
            }
            $done = ! in_array(false, array_map(static fn (array $lot): bool => $lot['received'] ?? false, $lots), true);
            $line->update(['stock_lots' => $lots] + ($done ? ['stock_status' => StockStatus::Done, 'stock_failure_reason' => null] : []));

            if ($done) {
                Ium::connection()->afterCommit(static fn () => event(new ReturnedGoodsRestocked($line->load('orderLine', 'rma.order'))));
            }
        });
    }

    public function failed(string $referenceType, string $referenceId, string $reason): void
    {
        $query = $referenceType === self::SHIPMENT
            ? FulfillmentBatch::query()->whereKey($referenceId)
            : RmaLine::query()->whereKey((int) $referenceId);

        $query->where('stock_status', '!=', StockStatus::Done->value)
            ->update(['stock_status' => StockStatus::Failed->value, 'stock_failure_reason' => $reason]);
    }

    private function restock(RmaLine $line): void
    {
        if ($line->quantity_received <= 0.0 || $line->stock_status === StockStatus::Done) {
            return;
        }

        // Goods that never left the stock do not enter it now
        $lots = $line->stock_lots ?? $this->lotsToReturn($line);
        if ($lots === []) {
            return;
        }

        if ($line->disposition !== RmaDisposition::Restock) {
            $line->update(['stock_lots' => $lots]);

            return;
        }

        $line->update([
            'stock_lots' => $lots,
            'stock_status' => $line->destination_bin_id === null ? StockStatus::Failed : StockStatus::Pending,
            'stock_failure_reason' => $line->destination_bin_id === null ? 'Choose where the returned goods are stored.' : null,
        ]);
        if ($line->destination_bin_id === null) {
            return;
        }

        foreach ($lots as $part => $lot) {
            if ($lot['received'] ?? false) {
                continue;
            }

            event(new StockReceiptRequested(new ReceiveStockData(
                sku: $line->orderLine->sku,
                quantity: (float) $lot['quantity'],
                destinationBinId: $line->destination_bin_id,
                batchNumber: $lot['batch'],
                unitCost: (float) $lot['unit_cost'],
                sourceType: self::RETURN,
                sourceId: $line->id . '-' . $part,
                referenceDoc: $line->rma->rma_number,
            )));
        }
    }

    /**
     * The lots the returned quantity left with, that no earlier return took back.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lotsToReturn(RmaLine $line): array
    {
        $shipped = FulfillmentBatchLine::query()
            ->where('sales_order_line_id', $line->sales_order_line_id)
            ->whereNotNull('stock_lots')
            ->orderBy('id')
            ->get()
            ->flatMap(static fn (FulfillmentBatchLine $line): array => $line->stock_lots)
            ->all();
        $earlier = RmaLine::query()
            ->where('sales_order_line_id', $line->sales_order_line_id)
            ->whereKeyNot($line->id)
            ->whereNotNull('stock_lots')
            ->get()
            ->flatMap(static fn (RmaLine $line): array => $line->stock_lots);
        $left = $shipped;
        foreach ($earlier as $lot) {
            [, $left] = $this->take($left, (float) $lot['quantity'], $lot['batch']);
        }

        $lots = [];
        $quantity = (float) $line->quantity_received;
        foreach ($this->lotsOfSerials($line->serial_numbers ?? [], false) as [$sku, $batch, $count]) {
            if ($sku === $line->orderLine->sku) {
                [$taken, $left] = $this->take($left, min($quantity, (float) $count), $batch);
                $lots = [...$lots, ...$taken];
                $quantity -= (float) array_sum(array_column($taken, 'quantity'));
            }
        }

        return [...$lots, ...$this->take($left, $quantity)[0]];
    }

    /**
     * @param array<int, string> $serials
     * @return array<int, array{0: string, 1: string, 2: int}> SKU, lot and how many
     */
    private function lotsOfSerials(array $serials, bool $toShip): array
    {
        $lots = [];
        foreach (self::$serials === [] ? [] : $serials as $serial) {
            $found = null;
            foreach (self::$serials as $resolver) {
                $found ??= $resolver($serial);
            }
            if ($found === null || ($toShip && ! $found['available'])) {
                throw new DomainException(sprintf($found === null ? 'Serial number [%s] is not known.' : 'Serial number [%s] is not available.', $serial));
            }
            $key = $found['sku'] . '|' . $found['batch'];
            $lots[$key] = [$found['sku'], $found['batch'], ($lots[$key][2] ?? 0) + 1];
        }

        return array_values($lots);
    }

    /**
     * @param array<int, array<string, mixed>> $lots
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} Taken, and left
     */
    private function take(array $lots, float $quantity, ?string $batch = null): array
    {
        $taken = [];
        $left = [];
        foreach ($lots as $lot) {
            $lot = ['batch' => $lot['batch'], 'quantity' => (float) $lot['quantity'], 'unit_cost' => (float) $lot['unit_cost']];
            $part = $batch !== null && $lot['batch'] !== $batch ? 0.0 : min($quantity, $lot['quantity']);
            if ($part > 0.00001) {
                $taken[] = ['quantity' => round($part, 4)] + $lot;
                $quantity = round($quantity - $part, 4);
            }
            if ($lot['quantity'] - $part > 0.00001) {
                $left[] = ['quantity' => round($lot['quantity'] - $part, 4)] + $lot;
            }
        }

        return [$taken, $left];
    }

    /**
     * @param array<int, array<string, mixed>> $lots
     */
    private function costOf(array $lots, float $quantity): ?float
    {
        if (abs(array_sum(array_column($lots, 'quantity')) - $quantity) > 0.0001 || in_array(0.0, array_column($lots, 'unit_cost'), true)) {
            return null;
        }

        return round(array_sum(array_map(static fn (array $lot): float => $lot['quantity'] * $lot['unit_cost'], $lots)), 4);
    }

    /**
     * @return Collection<int, FulfillmentBatchLine>
     */
    private function stockedLines(FulfillmentBatch $batch): Collection
    {
        $batch->loadMissing('lines.orderLine', 'order');
        $skus = StockLevel::query()
            ->whereIn('sku', $batch->lines->map(static fn (FulfillmentBatchLine $line): ?string => $line->orderLine?->sku)->filter()->unique()->values())
            ->distinct()
            ->pluck('sku')
            ->all();

        return $batch->lines->filter(static fn (FulfillmentBatchLine $line): bool => $line->quantity > 0 && in_array($line->orderLine?->sku, $skus, true))->values();
    }
}
