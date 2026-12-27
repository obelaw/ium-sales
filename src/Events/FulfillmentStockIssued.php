<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Events;

use Obelaw\Ium\Sales\Models\FulfillmentBatch;

/**
 * The goods of a shipment left the stock. Each line has its cost and the lots it came from.
 */
final class FulfillmentStockIssued
{
    public function __construct(public readonly FulfillmentBatch $batch) {}
}
