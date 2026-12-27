<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Enums;

/**
 * Where a shipment or a return stands with the inventory module.
 */
enum StockStatus: string
{
    /** Nothing in it is kept in the stock. */
    case None = 'none';
    case Pending = 'pending';
    case Done = 'done';
    case Failed = 'failed';
}
