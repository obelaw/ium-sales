<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Events;

use Obelaw\Ium\Sales\Models\ReturnMerchandiseAuthorization;

/**
 * Returned goods arrived and were inspected. Each line has its disposition and the lots it came from.
 */
final class RmaGoodsReceived
{
    public function __construct(public readonly ReturnMerchandiseAuthorization $rma) {}
}
