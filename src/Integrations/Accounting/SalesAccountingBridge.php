<?php

declare(strict_types=1);

namespace Obelaw\Ium\Sales\Integrations\Accounting;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;
use Obelaw\Ium\Accounting\Models\JournalEntry;
use Obelaw\Ium\Facades\Ium;
use Obelaw\Ium\Sales\Enums\SalesConfigEnum;
use Obelaw\Ium\Sales\Models\Customer;
use Obelaw\Ium\Sales\Models\FulfillmentBatch;
use Obelaw\Ium\Sales\Models\FulfillmentBatchLine;
use Obelaw\Ium\Sales\Models\ReturnMerchandiseAuthorization;
use Obelaw\Ium\Sales\Models\RmaLine;
use Obelaw\Ium\Sales\Models\SalesOrder;
use Obelaw\Ium\Sales\Models\SalesOrderPayment;
use Obelaw\Ium\Support\Money;
use Throwable;

/**
 * Anti-Corruption Bridge between Sales (OMS) and Accounting (FMS / General Ledger).
 *
 * Translates operational commercial events into zero-sum, balanced double-entry vouchers
 * compatible with `obelaw/ium-accounting` v1.0 (`AclIngestData`).
 * Operates strictly with defensive domain existence checks to guarantee zero hard-coupling.
 */
class SalesAccountingBridge
{
    private const ACL_DTO_CLASS = '\Obelaw\Ium\Accounting\Data\AclIngestData';

    /** The name a customer has on a journal line, whoever writes it */
    public const PARTY_TYPE = 'sales_customer';

    /** Payments that end in the cash drawer; the rest go to the bank */
    public const CASH_METHODS = ['cash', 'cod', 'cash_on_delivery'];

    /**
     * Determine if the accounting domain is available and enabled.
     */
    public function isAvailable(): bool
    {
        $enabled = ium_config(SalesConfigEnum::AccountingEnabled, 'auto');

        if ($enabled === false || $enabled === 'disabled' || $enabled === 0 || $enabled === '0') {
            return false;
        }

        if (! function_exists('ium')) {
            return false;
        }

        try {
            return ium()->hasDomain('accounting') && class_exists(self::ACL_DTO_CLASS);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Accounting keeps an entry it refuses, with the reason, so the user can fix it and send it again.
     *
     * @param array<string, mixed> $payload
     */
    private function post(array $payload): ?object
    {
        $acl = ium()->accounting()->acl();
        // Until the workspace is migrated there is nowhere to keep a refused entry, so it is posted directly
        if (method_exists($acl, 'submit') && $acl->isReady()) {
            return $acl->submit($payload)?->journalEntry;
        }

        return $acl->ingest((self::ACL_DTO_CLASS)::fromArray($payload));
    }

    /**
     * Cost of the goods of a shipment, once the stock answered with it. A cost that is not complete is
     * not posted in part.
     *
     * Debit: Cost of Goods Sold (5000)
     * Credit: Inventory (1200)
     */
    public function postShipmentCost(FulfillmentBatch $batch): ?object
    {
        $lines = $batch->lines->filter(static fn (FulfillmentBatchLine $line): bool => $line->stock_lots !== null);
        if ($lines->contains(static fn (FulfillmentBatchLine $line): bool => $line->cost === null)) {
            return null;
        }

        return $this->postCost((float) $lines->sum('cost'), true, [
            'event_name' => 'sales.goods_shipped',
            'document_reference' => $batch->order?->order_number ?? $batch->batch_number,
            'transaction_date' => $batch->shipped_at?->format('Y-m-d') ?? date('Y-m-d'),
            'source_type' => 'sales_fulfillment_batch',
            'source_id' => $batch->id,
            'idempotency_key' => 'sales:shipment:cost:' . $batch->id,
            'narration' => sprintf('Cost of goods shipped [%s]', $batch->batch_number),
        ]);
    }

    /**
     * Returned goods are back in the stock: their cost comes back too.
     */
    public function postReturnedCost(RmaLine $line): ?object
    {
        $lots = $line->stock_lots ?? [];
        if (in_array(0.0, array_map(static fn (array $lot): float => (float) $lot['unit_cost'], $lots), true)) {
            return null;
        }

        return $this->postCost(array_sum(array_map(static fn (array $lot): float => $lot['quantity'] * $lot['unit_cost'], $lots)), false, [
            'event_name' => 'sales.goods_returned',
            'document_reference' => $line->rma->rma_number,
            'transaction_date' => date('Y-m-d'),
            'source_type' => 'rma',
            'source_id' => $line->rma_id,
            'idempotency_key' => 'sales:return:cost:' . $line->id,
            'narration' => sprintf('Cost of goods returned [%s]', $line->rma->rma_number),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postCost(float $cost, bool $sold, array $payload): ?object
    {
        if (! $this->isAvailable()) {
            return null;
        }

        try {
            $currency = ium()->accounting()->currencies()->base()->code;
            $amount = Money::fromMajor(round($cost, 4), $currency)->amount;
            if ($amount <= 0) {
                return null;
            }

            $cogs = $this->account(SalesConfigEnum::AccountingCogsCode, '5000');
            $inventory = $this->account(SalesConfigEnum::AccountingInventoryCode, '1200');

            return $this->post($payload + [
                'currency' => $currency,
                'auto_post' => (bool) ium_config(SalesConfigEnum::AccountingAutoPost, true),
                'amount' => $amount,
                'debit_account_code' => $sold ? $cogs : $inventory,
                'credit_account_code' => $sold ? $inventory : $cogs,
            ]);
        } catch (Throwable $e) {
            Log::warning(sprintf('SalesAccountingBridge: failed to post [%s]: %s', $payload['idempotency_key'], $e->getMessage()), ['exception' => $e]);

            return null;
        }
    }

    /**
     * Ingest commercial invoice into Accounting General Ledger.
     *
     *   Debit:  Accounts Receivable (1100)  = grand_total, in the name of the customer
     *   Credit: Sales Revenue (4000)        = grand_total - tax - shipping
     *   Credit: Tax Payable (2200)          = tax_total       (when > 0)
     *   Credit: Shipping Revenue (4100)     = shipping_total  (when > 0)
     */
    public function postOrderInvoice(SalesOrder $order): ?object
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $currency = $order->currency ?: 'USD';
        $grandTotalMinor = $order->grand_total_minor;
        if ($grandTotalMinor <= 0) {
            return null;
        }

        try {
            $receivablesCode = $this->account(SalesConfigEnum::AccountingReceivablesCode, '1100');
            $revenueCode = $this->account(SalesConfigEnum::AccountingRevenueCode, '4000');
            $taxPayableCode = $this->account(SalesConfigEnum::AccountingTaxPayableCode, '2200');
            $shippingCode = $this->account(SalesConfigEnum::AccountingShippingCode, '4100');
            $autoPost = (bool) ium_config(SalesConfigEnum::AccountingAutoPost, true);

            $taxMinor = $order->tax_total_minor;
            $shippingMinor = $order->shipping_total_minor;
            $netRevenueMinor = $grandTotalMinor - $taxMinor - $shippingMinor;

            $payload = [
                'event_name' => 'sales.order.invoiced',
                'document_reference' => $order->order_number,
                'transaction_date' => $order->confirmed_at?->format('Y-m-d') ?? date('Y-m-d'),
                'currency' => $currency,
                'source_type' => 'sales_order',
                'source_id' => $order->id,
                'auto_post' => $autoPost,
                'idempotency_key' => 'sales:order:invoice:' . $order->id,
                'narration' => sprintf('Commercial invoice for sales order [%s]', $order->order_number),
                'metadata' => [
                    'order_number' => $order->order_number,
                    'channel_code' => $order->channel_code,
                    'customer_id' => $order->customer_id,
                    'subtotal' => $order->subtotal,
                    'discount_total' => $order->discount_total,
                    'tax_total' => $order->tax_total,
                    'shipping_total' => $order->shipping_total,
                ],
            ];

            $payload['lines'] = [
                [
                    'account_code' => $receivablesCode,
                    'type' => 'debit',
                    'amount' => $grandTotalMinor,
                    'narration' => sprintf('Accounts receivable for order [%s]', $order->order_number),
                ] + $this->party($order),
            ];
            foreach ([
                [$revenueCode, $netRevenueMinor, 'Sales revenue for order [%s]'],
                [$taxPayableCode, $taxMinor, 'Sales tax payable for order [%s]'],
                [$shippingCode, $shippingMinor, 'Shipping revenue for order [%s]'],
            ] as [$code, $amount, $narration]) {
                if ($amount > 0) {
                    $payload['lines'][] = [
                        'account_code' => $code,
                        'type' => 'credit',
                        'amount' => $amount,
                        'narration' => sprintf($narration, $order->order_number),
                    ];
                }
            }

            $entry = $this->post($payload);
            if ($entry === null) {
                return null;
            }

            $meta = $order->metadata ?? [];
            $meta['accounting_journal_entry_id'] = $entry->id;
            $order->metadata = $meta;
            $order->saveQuietly();

            return $entry;
        } catch (Throwable $e) {
            Log::warning(sprintf('SalesAccountingBridge: failed to post invoice for order [%s]: %s', $order->order_number, $e->getMessage()), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Ingest customer payment receipt into General Ledger.
     *
     * Debit: Cash (1000) when it was paid in cash, or Bank (1010)
     * Credit: Accounts Receivable (1100), in the name of the customer
     */
    public function postPaymentReceipt(SalesOrder $order, SalesOrderPayment $payment): ?object
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $currency = $payment->currency ?: ($order->currency ?: 'USD');
        $amountMinor = $payment->amount_minor > 0
            ? (int) $payment->amount_minor
            : Money::fromMajor((float) $payment->amount, $currency)->amount;

        if ($amountMinor <= 0) {
            return null;
        }

        try {
            $moneyCode = in_array($payment->payment_method, self::CASH_METHODS, true)
                ? $this->account(SalesConfigEnum::AccountingCashCode, '1000')
                : $this->account(SalesConfigEnum::AccountingBankCode, '1010');
            $receivablesCode = $this->account(SalesConfigEnum::AccountingReceivablesCode, '1100');
            $autoPost = (bool) ium_config(SalesConfigEnum::AccountingAutoPost, true);

            $entry = $this->post([
                'event_name' => 'sales.payment.received',
                'document_reference' => $payment->payment_reference,
                'transaction_date' => $payment->paid_at?->format('Y-m-d') ?? date('Y-m-d'),
                'currency' => $currency,
                'lines' => [
                    ['account_code' => $moneyCode, 'type' => 'debit', 'amount' => $amountMinor],
                    ['account_code' => $receivablesCode, 'type' => 'credit', 'amount' => $amountMinor] + $this->partyOfInvoice($order, $receivablesCode),
                ],
                'source_type' => 'sales_order_payment',
                'source_id' => $payment->id,
                'auto_post' => $autoPost,
                'idempotency_key' => 'sales:payment:' . $payment->id,
                'narration' => sprintf('Payment receipt [%s] for order [%s]', $payment->payment_reference, $order->order_number),
                'metadata' => [
                    'order_number' => $order->order_number,
                    'payment_reference' => $payment->payment_reference,
                    'payment_method' => $payment->payment_method,
                ],
            ]);
            if ($entry === null) {
                return null;
            }

            $meta = $payment->metadata ?? [];
            $meta['accounting_journal_entry_id'] = $entry->id;
            $payment->metadata = $meta;
            $payment->saveQuietly();

            return $entry;
        } catch (Throwable $e) {
            Log::warning(sprintf('SalesAccountingBridge: failed to post payment [%s]: %s', $payment->payment_reference, $e->getMessage()), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Ingest customer return credit note into General Ledger.
     *
     * Debit: Sales Returns & Allowances (4200)
     * Credit: Accounts Receivable (1100), in the name of the customer
     */
    public function postRmaCreditNote(ReturnMerchandiseAuthorization $rma, float $refundAmount): ?object
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $rma->loadMissing('order');
        $currency = $rma->order?->currency ?: 'USD';
        $amountMinor = Money::fromMajor($refundAmount, $currency)->amount;

        if ($amountMinor <= 0) {
            return null;
        }

        try {
            $returnsCode = $this->account(SalesConfigEnum::AccountingReturnsCode, '4200');
            $receivablesCode = $this->account(SalesConfigEnum::AccountingReceivablesCode, '1100');
            $autoPost = (bool) ium_config(SalesConfigEnum::AccountingAutoPost, true);

            $entry = $this->post([
                'event_name' => 'sales.rma.credit_approved',
                'document_reference' => $rma->rma_number,
                'transaction_date' => date('Y-m-d'),
                'currency' => $currency,
                'lines' => [
                    ['account_code' => $returnsCode, 'type' => 'debit', 'amount' => $amountMinor],
                    ['account_code' => $receivablesCode, 'type' => 'credit', 'amount' => $amountMinor] + ($rma->order === null ? [] : $this->partyOfInvoice($rma->order, $receivablesCode)),
                ],
                'source_type' => 'rma',
                'source_id' => $rma->id,
                'auto_post' => $autoPost,
                'idempotency_key' => 'sales:rma:credit:' . $rma->id,
                'narration' => sprintf('Credit note for return [%s]', $rma->rma_number),
                'metadata' => [
                    'rma_number' => $rma->rma_number,
                    'order_number' => $rma->order?->order_number,
                    'reason_code' => $rma->reason_code,
                ],
            ]);
            if ($entry === null) {
                return null;
            }

            $meta = $rma->metadata ?? [];
            $meta['accounting_journal_entry_id'] = $entry->id;
            $rma->metadata = $meta;
            $rma->saveQuietly();

            return $entry;
        } catch (Throwable $e) {
            Log::warning(sprintf('SalesAccountingBridge: failed to post credit note for RMA [%s]: %s', $rma->rma_number, $e->getMessage()), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Reverse an invoiced order on the General Ledger via Storno reversal.
     */
    public function reverseOrderInvoice(SalesOrder $order, string $reason): ?object
    {
        if (! $this->isAvailable()) {
            return null;
        }

        try {
            $acl = ium()->accounting()->acl();
            if (method_exists($acl, 'withdraw')) {
                $acl->withdraw('sales:order:invoice:' . $order->id);
            }

            $journalEntry = $this->invoiceEntry($order);
            if (! $journalEntry) {
                return null;
            }
            $journalEntryId = $journalEntry->id;

            $statusValue = is_object($journalEntry->status) ? $journalEntry->status->value : (string) $journalEntry->status;
            if ($statusValue !== 'posted') {
                return null;
            }

            return ium()->accounting()->journalEntries()->reverse(
                entryId: (int) $journalEntryId,
                reason: sprintf('Order [%s] cancelled: %s', $order->order_number, $reason),
                actorId: 'sales-bridge',
            );
        } catch (Throwable $e) {
            Log::warning(sprintf('SalesAccountingBridge: failed to reverse voucher for order [%s]: %s', $order->order_number, $e->getMessage()), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * The account the workspace chose for this, or the configured one.
     */
    private function account(SalesConfigEnum $account, string $default): string
    {
        return (string) (ium_config($account) ?: Ium::settings()->get($account->value, $default) ?: $default);
    }

    /**
     * Who owes the order. Orders of guests, or of customers kept in another module, have nobody here.
     *
     * @return array{party_type?: string, party_id?: int}
     */
    private function party(SalesOrder $order): array
    {
        $model = Relation::getMorphedModel((string) $order->customer_type) ?? (string) $order->customer_type;

        return is_a($model, Customer::class, true) && (int) $order->customer_id > 0
            ? ['party_type' => self::PARTY_TYPE, 'party_id' => (int) $order->customer_id]
            : [];
    }

    /**
     * What settles an invoice carries the name only if the invoice does: older invoices were posted without
     * it, and a payment alone would show the customer as paid in advance.
     *
     * @return array{party_type?: string, party_id?: int}
     */
    private function partyOfInvoice(SalesOrder $order, string $receivablesCode): array
    {
        $invoice = $this->invoiceEntry($order);
        $owed = $invoice?->lines()->whereHas('account', static fn ($query) => $query->where('code', $receivablesCode))->first();

        return $owed !== null && $owed->party_id === null ? [] : $this->party($order);
    }

    /**
     * An invoice that was refused and sent again is not in the metadata of the order.
     */
    private function invoiceEntry(SalesOrder $order): ?JournalEntry
    {
        return JournalEntry::find((int) ($order->metadata['accounting_journal_entry_id'] ?? 0))
            ?? JournalEntry::where('idempotency_key', 'sales:order:invoice:' . $order->id)->first();
    }
}
