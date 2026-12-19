<?php

namespace App\Services\Chat;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class ChatFunnelTracker
{
    public function record(string $hash, int $company, ?int $branch, ?int $customer, int $count, int $total, bool $checkout, ?int $order): void
    {
        DB::transaction(function () use ($hash, $company, $branch, $customer, $count, $total, $checkout, $order) {
            $table = DB::table('chat_funnel_sessions');
            $table->insertOrIgnore(['session_hash' => $hash, 'company_id' => $company, 'visited_at' => now()]);
            $query = $table->where('company_id', $company)->where('session_hash', $hash);
            $row = (clone $query)->lockForUpdate()->first();
            if (! $row || $row->order_id) {
                return;
            }
            $data = ['branch_id' => $branch, 'customer_id' => $customer];
            if ($count && ! $row->cart_added_at) {
                $data['cart_added_at'] = now();
            }
            if (! $order && ($count !== (int) $row->last_cart_items_count || $total !== (int) $row->last_cart_total)) {
                $data += ['last_cart_at' => now(), 'last_cart_total' => $total, 'last_cart_items_count' => $count];
            }
            if ($checkout && ! $row->checkout_started_at) {
                $data['checkout_started_at'] = now();
            }
            if ($order) {
                $data += ['order_id' => $order, 'order_created_at' => now()];
            }
            $query->update($data);
        });
        if ($order && Payment::where('order_id', $order)->where('status', 'paid')->exists()) {
            $this->paid($order);
        }
    }

    public function paid(int $order): void
    {
        DB::table('chat_funnel_sessions')->where('order_id', $order)->whereNull('paid_at')->update(['paid_at' => now()]);
    }
}
