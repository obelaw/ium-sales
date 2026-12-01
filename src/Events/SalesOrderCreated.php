<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Events;

use Obelaw\Ium\Sales\Models\SalesOrder;

/**
 * Emitted when a new sales order is created in a workspace.
 */
final class SalesOrderCreated
{
    public function __construct(
        public readonly SalesOrder $order
    ) {}
}
