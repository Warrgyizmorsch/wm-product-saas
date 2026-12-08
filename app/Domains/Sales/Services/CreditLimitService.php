<?php

namespace App\Domains\Sales\Services;

use App\Domains\Accounting\Services\PartyAccountService;
use App\Domains\CRM\Models\Customer;
use App\Domains\Sales\Models\SalesOrder;

/**
 * Credit limit check on sales orders (PDF exception 8: "C-01 credit limit exceeded on a 1.6 Cr order", report SAL-05).
 *
 * The limit is the one on the customer's CRM account (0 = no limit set, nothing is checked). Exposure =
 *   net outstanding  (the customer's ledger balance: unpaid invoices less advances and credits in hand; invoice balances when
 *                     Accounting is not on)
 * + open orders      (confirmed orders not yet fully invoiced: order total less what is already invoiced)
 * + this order       (when it is being confirmed).
 * Example C-01: SO-101 of 10,620,000 open (or invoiced and unpaid) uses 70.8% of the 15,000,000 limit; a 1.6 Cr order adds 16,000,000.
 */
class CreditLimitService
{
    /** Statuses of an order that is confirmed but not finished: its unbilled value counts as exposure. */
    public const OPEN_STATUSES = ['Confirmed', 'In Fulfillment', 'Processing', 'Partially Shipped', 'Partially Delivered'];

    public function limitFor(Customer $customer): float
    {
        // Not scoped by owner: the limit applies to everyone who confirms an order, not only to the account owner.
        $account = $customer->crmAccount()->withoutGlobalScope('rbac_scope')->first();

        return (float) ($account?->credit_limit ?? 0);
    }

    /** @return array{net_outstanding: float, open_orders: float, exposure: float} */
    public function exposure(Customer $customer, ?int $exceptOrderId = null): array
    {
        $party = app(PartyAccountService::class);
        $net = $party->available()
            ? (float) $party->summary('customer', (int) $customer->id)['balance']
            : (float) $customer->invoices()->whereNotIn('status', ['Cancelled', 'Void'])->sum('balance_due');

        $open = 0.0;
        $orders = SalesOrder::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', self::OPEN_STATUSES)
            ->when($exceptOrderId, fn ($q) => $q->where('id', '!=', $exceptOrderId))
            ->get();
        foreach ($orders as $order) {
            $invoiced = (float) $order->invoices()->where('status', '!=', 'Cancelled')->sum('total_amount');
            $open += max(0.0, (float) $order->total_amount - $invoiced);
        }

        return ['net_outstanding' => round($net, 2), 'open_orders' => round($open, 2), 'exposure' => round($net + $open, 2)];
    }

    /**
     * Would confirming this order take the customer over the limit?
     *
     * @return array{applies: bool, exceeded: bool, limit: float, exposure: float, order: float, projected: float, over_by: float, utilisation: float, message: string}
     */
    public function check(SalesOrder $order): array
    {
        $customer = $order->customer;
        $limit = $customer ? $this->limitFor($customer) : 0.0;
        $result = ['applies' => false, 'exceeded' => false, 'limit' => $limit, 'exposure' => 0.0, 'order' => (float) $order->total_amount,
            'projected' => 0.0, 'over_by' => 0.0, 'utilisation' => 0.0, 'message' => ''];

        if (! $customer || $limit <= 0) {
            return $result;
        }

        $exposure = $this->exposure($customer, (int) $order->id)['exposure'];
        $projected = round($exposure + (float) $order->total_amount, 2);
        $exceeded = $projected > $limit + 0.005;

        $result['applies'] = true;
        $result['exceeded'] = $exceeded;
        $result['exposure'] = $exposure;
        $result['projected'] = $projected;
        $result['over_by'] = $exceeded ? round($projected - $limit, 2) : 0.0;
        $result['utilisation'] = round($projected / $limit * 100, 1);
        $result['message'] = $exceeded
            ? sprintf(
                'Credit limit exceeded for %s: limit %s, already used %s (outstanding plus open orders), this order %s, so %s in all (%s%% of the limit, %s over).',
                $customer->name, format_currency($limit), format_currency($exposure), format_currency((float) $order->total_amount),
                format_currency($projected), rtrim(rtrim(number_format($result['utilisation'], 1, '.', ''), '0'), '.'), format_currency($result['over_by'])
            )
            : '';

        return $result;
    }
}
