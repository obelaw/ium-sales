<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Obelaw\Ium\Accounting\Data\CreateAccountData;
use Obelaw\Ium\Accounting\Enums\AccountType;
use Obelaw\Ium\Accounting\Models\Account;
use Obelaw\Ium\Accounting\Models\PostingRequest;
use Obelaw\Ium\Accounting\Providers\ObelawAccountingServiceProvider;
use Obelaw\Ium\Inventory\Data\ReceiveStockData;
use Obelaw\Ium\Inventory\Models\StockLevel;
use Obelaw\Ium\Inventory\Providers\ObelawInventoryServiceProvider;
use Obelaw\Ium\Sales\Data\CreateRmaDto;
use Obelaw\Ium\Sales\Data\CreateSalesOrderDto;
use Obelaw\Ium\Sales\Data\MarkShippedDto;
use Obelaw\Ium\Sales\Data\ReceiveRmaGoodsDto;
use Obelaw\Ium\Sales\Data\RmaLineDto;
use Obelaw\Ium\Sales\Data\SalesOrderLineDto;
use Obelaw\Ium\Sales\Enums\OrderStatus;
use Obelaw\Ium\Sales\Enums\StockStatus;
use Obelaw\Ium\Sales\Exceptions\InvalidOrderStateTransitionException;
use Obelaw\Ium\Sales\Integrations\Inventory\InventoryBridge;
use Obelaw\Ium\Sales\Integrations\Shipping\ShipmentListener;
use Obelaw\Ium\Sales\Models\FulfillmentBatch;
use Obelaw\Ium\Sales\Models\SalesOrder;
use Obelaw\Ium\Sales\Providers\ObelawSalesServiceProvider;

beforeEach(function () {
    if (! class_exists(ObelawInventoryServiceProvider::class) || ! class_exists(ObelawAccountingServiceProvider::class)) {
        $this->markTestSkipped('Requires ium-inventory and ium-accounting.');
    }

    $this->app->register(ObelawInventoryServiceProvider::class);
    $this->app->register(ObelawAccountingServiceProvider::class);
    ium()->inventory()->migrate();
    $this->artisan('ium:migrate')->run();
    ium()->accounting()->currencies()->ensureBase('EGP');
    ium()->accounting()->accounts()->installMissing([
        new CreateAccountData('1100', 'Customers', AccountType::ASSET),
        new CreateAccountData('1200', 'Stock', AccountType::ASSET),
        new CreateAccountData('4000', 'Sales', AccountType::REVENUE),
        new CreateAccountData('5000', 'Cost of sales', AccountType::EXPENSE),
    ]);

    $wms = ium()->inventory()->wms();
    $warehouse = $wms->createWarehouse('FIN', 'Finished');
    $this->bin = $wms->createBin($warehouse->id, $wms->createZone($warehouse->id, 'Z', 'Z')->id, 'F-1')->id;
    foreach ([['L1', 2, 80], ['L2', 5, 90]] as [$lot, $quantity, $cost]) {
        ium()->inventory()->ledger()->receive(new ReceiveStockData(sku: 'ITEM', quantity: $quantity, destinationBinId: $this->bin, batchNumber: $lot, unitCost: $cost));
    }
});

function salesOrder(float $quantity, string $sku = 'ITEM'): SalesOrder
{
    return ium()->sales()->orders()->create(new CreateSalesOrderDto(
        lines: [new SalesOrderLineDto(sku: $sku, name: $sku, unitPrice: 900, quantity: $quantity), new SalesOrderLineDto(sku: 'SERVICE', name: 'Gift wrap', unitPrice: 0, quantity: 1)],
        currency: 'EGP',
    ));
}

function onShelf(): float
{
    return (float) StockLevel::where('sku', 'ITEM')->sum('on_hand_quantity');
}

function booksOf(string ...$codes): array
{
    return array_map(static fn (string $code): float => Account::where('code', $code)->sole()->current_balance / 100, $codes);
}

it('takes a shipment out of the stock and posts what it cost', function () {
    $order = salesOrder(3);
    $shipment = ium()->sales()->fulfillment()->shipOrder($order);
    $line = $shipment->refresh()->lines()->first();

    expect($order->refresh()->status)->toBe(OrderStatus::Shipped)
        ->and($shipment->stock_status)->toBe(StockStatus::Done)
        ->and($line->cost)->toBe(250.0)
        ->and(array_column($line->stock_lots, 'batch'))->toBe(['L1', 'L2'])
        ->and(onShelf())->toBe(4.0)
        ->and(booksOf('1100', '1200', '4000', '5000'))->toBe([2700.0, -250.0, 2700.0, 250.0])
        // Every sign that the order left may arrive: it leaves once
        ->and(ium()->sales()->fulfillment()->shipOrder($order))->toBeNull()
        ->and(fn () => ium()->sales()->fulfillment()->markBatchShipped($shipment, new MarkShippedDto()))->toThrow(InvalidOrderStateTransitionException::class)
        ->and(onShelf())->toBe(4.0);
});

it('ships the parcel a courier took and keeps the rest of the order', function () {
    $order = salesOrder(3);
    $event = fn (float $quantity) => (object) ['document' => (object) ['document_number' => 'TRK-1', 'order' => (object) [
        'order_reference' => $order->order_number, 'account' => (object) ['name' => 'Courier'], 'items' => [(object) ['sku' => 'ITEM', 'quantity' => $quantity]],
    ]]];

    app(ShipmentListener::class)->handle($event(1));
    expect($order->refresh()->status)->toBe(OrderStatus::PartiallyShipped)
        ->and(FulfillmentBatch::where('status', 'shipped')->sole()->tracking_number)->toBe('TRK-1')
        ->and(onShelf())->toBe(6.0);

    ium()->sales()->fulfillment()->shipOrder($order);
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped)
        ->and(onShelf())->toBe(4.0)
        ->and(booksOf('5000'))->toBe([250.0]);
});

it('keeps a shipment the stock refused, with its reason, and sends it again', function () {
    $shipment = ium()->sales()->fulfillment()->shipOrder(salesOrder(9))->refresh();
    expect($shipment->stock_status)->toBe(StockStatus::Failed)
        ->and($shipment->stock_failure_reason)->toContain('needs 9')
        ->and(booksOf('5000'))->toBe([0.0]);

    ium()->inventory()->ledger()->receive(new ReceiveStockData(sku: 'ITEM', quantity: 5, destinationBinId: $this->bin, batchNumber: 'L3', unitCost: 100));
    expect(app(InventoryBridge::class)->retryShipment($shipment)->stock_status)->toBe(StockStatus::Done)
        ->and(booksOf('5000'))->toBe([810.0]);
});

it('leaves out products the stock does not know, and never posts part of a cost', function () {
    expect(ium()->sales()->fulfillment()->shipOrder(salesOrder(1, 'UNKNOWN'))->refresh()->stock_status)->toBe(StockStatus::None);

    ium()->inventory()->ledger()->receive(new ReceiveStockData(sku: 'FREE', quantity: 5, destinationBinId: $this->bin, batchNumber: 'F1', unitCost: 0));
    $shipment = ium()->sales()->fulfillment()->shipOrder(salesOrder(1, 'FREE'))->refresh();
    expect($shipment->stock_status)->toBe(StockStatus::Done)
        ->and($shipment->lines()->first()->cost)->toBeNull()
        ->and(booksOf('5000'))->toBe([0.0]);
});

it('puts a good return back at the cost it left with, and nothing for a damaged one', function () {
    $order = salesOrder(3);
    ium()->sales()->fulfillment()->shipOrder($order);
    $rmas = ium()->sales()->rmas();
    $receive = function (float $quantity, string $disposition, ?int $bin) use ($order, $rmas) {
        $rma = $rmas->authorize($rmas->request(new CreateRmaDto(salesOrderId: $order->id, reasonCode: 'CHANGED_MIND', lines: [new RmaLineDto($order->lines()->first()->id, $quantity)])));
        $rma = $rmas->receiveGoods($rma, new ReceiveRmaGoodsDto([['rma_line_id' => $rma->lines()->sole()->id, 'quantity_received' => $quantity, 'disposition' => $disposition, 'destination_bin_id' => $bin]]));
        $rmas->approveCredit($rma);

        return $rma->lines()->sole();
    };

    $line = $receive(1, 'restock', null);
    expect($line->stock_status)->toBe(StockStatus::Failed)->and(onShelf())->toBe(4.0);
    $line = app(InventoryBridge::class)->retryReturn($line, $this->bin);
    expect($line->stock_status)->toBe(StockStatus::Done)
        ->and(onShelf())->toBe(5.0)
        ->and(booksOf('1200', '5000'))->toBe([-170.0, 170.0]);

    expect($receive(1, 'scrap', $this->bin)->stock_status)->toBe(StockStatus::None)->and(onShelf())->toBe(5.0);

    // The scrapped one was the last of the first lot, so this one is from the second
    $receive(1, 'restock', $this->bin);
    expect(onShelf())->toBe(6.0)->and(booksOf('1200', '5000'))->toBe([-80.0, 80.0]);
});

it('shows an invoice accounting refused, and drops it when the order is cancelled', function () {
    Account::where('code', '4000')->delete();
    $order = ium()->sales()->orders()->confirm(salesOrder(1));
    expect(PostingRequest::failed()->sole()->event_name)->toBe('sales.order.invoiced');

    ium()->sales()->orders()->cancel($order, 'Changed mind');
    expect(PostingRequest::count())->toBe(0);
});
