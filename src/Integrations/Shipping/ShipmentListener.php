<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Integrations\Shipping;

use Obelaw\Ium\Sales\Data\MarkShippedDto;
use Obelaw\Ium\Sales\Models\SalesOrder;
use Obelaw\Ium\Sales\Services\FulfillmentService;

/**
 * A courier took a delivery order: the sales order it refers to is shipped too.
 */
class ShipmentListener
{
    public const EVENT = 'Obelaw\\Ium\\Shipping\\Events\\ShipmentCreated';

    public function __construct(private readonly FulfillmentService $fulfillment) {}

    public function handle(object $event): void
    {
        // The courier already has the parcel, so a problem here must not undo the shipment
        rescue(function () use ($event): void {
            $delivery = $event->document->order;
            $order = blank($delivery?->order_reference) ? null : SalesOrder::query()->where('order_number', $delivery->order_reference)->first();
            if ($order === null) {
                return;
            }

            $quantities = [];
            foreach ($delivery->items as $item) {
                if (blank($item->sku)) {
                    $quantities = null;

                    break;
                }
                $quantities[$item->sku] = ($quantities[$item->sku] ?? 0.0) + (float) $item->quantity;
            }

            $this->fulfillment->shipOrder($order, new MarkShippedDto(
                carrierCode: $delivery->account?->name,
                trackingNumber: $event->document->document_number,
            ), $quantities ?: null);
        });
    }
}
