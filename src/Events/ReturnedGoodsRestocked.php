<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Events;

use Obelaw\Ium\Sales\Models\RmaLine;

/**
 * Goods in good condition went back into the stock, at the cost they left it with.
 */
final class ReturnedGoodsRestocked
{
    public function __construct(public readonly RmaLine $line) {}
}
