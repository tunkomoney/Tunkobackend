<?php

namespace App\Services\Admin;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only projection of the operation tables. Ledger and user transaction
 * entries are deliberately excluded because they describe legs of operations.
 */
class TransferManagementService
{
    private function operations(): Builder
    {
        $wallet = DB::table('wallet_transfers as w')
            ->leftJoin('users as s', 's.id', '=', 'w.sender_id')
            ->leftJoin('users as r', 'r.id', '=', 'w.recipient_id')
            ->selectRaw("w.id, 'wallet' as kind, w.reference, concat_ws(' ', s.first_name, s.last_name) as sender,
                concat_ws(' ', r.first_name, r.last_name) as recipient, null::text as sender_country,
                null::text as recipient_country, w.currency as sender_currency, w.currency as recipient_currency,
                w.amount, w.fee, w.total, w.amount as recipient_amount, null::numeric as exchange_rate,
                null::text as provider, w.status, null::text as collection_status, w.created_at");

        $office = DB::table('office_transfers as o')
            ->leftJoin('users as s', 's.id', '=', 'o.sender_id')
            ->leftJoin('offices as f', 'f.id', '=', 'o.destination_office_id')
            ->leftJoin('countries as c', 'c.id', '=', 'o.destination_country_id')
            ->selectRaw("o.id, 'office' as kind, o.reference, concat_ws(' ', s.first_name, s.last_name) as sender,
                concat_ws(' ', o.recipient_first_name, o.recipient_last_name) as recipient, null::text as sender_country,
                c.name as recipient_country, o.currency as sender_currency, null::text as recipient_currency,
                o.amount, o.fee, o.total, null::numeric as recipient_amount, null::numeric as exchange_rate,
                f.name as provider, o.status, o.status as collection_status, o.created_at");

        // Legacy external transfers do not store the sending currency.
        $external = DB::table('transfers as t')
            ->leftJoin('users as s', 's.id', '=', 't.user_id')
            ->leftJoin('users as r', 'r.id', '=', 't.recipient_id')
            ->selectRaw("t.id, 'external' as kind, t.reference, concat_ws(' ', s.first_name, s.last_name) as sender,
                concat_ws(' ', r.first_name, r.last_name) as recipient, null::text as sender_country,
                t.destination_country as recipient_country, null::text as sender_currency,
                t.destination_currency as recipient_currency, t.send_amount as amount, t.fee, t.total,
                t.receive_amount as recipient_amount, t.exchange_rate, null::text as provider,
                t.status, null::text as collection_status, t.created_at");

        return DB::query()->fromSub($wallet->unionAll($office)->unionAll($external), 'operations');
    }

    private function filtered(array $filters): Builder
    {
        $query = $this->operations();
        foreach (['kind', 'status', 'sender_currency', 'recipient_currency'] as $field) {
            if (!empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        foreach (['sender', 'recipient', 'reference'] as $field) {
            if (!empty($filters[$field])) {
                $query->where($field, 'ilike', '%'.$filters[$field].'%');
            }
        }
        if (!empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'ilike', $search)->orWhere('sender', 'ilike', $search)
                    ->orWhere('recipient', 'ilike', $search);
            });
        }
        if (!empty($filters['from_date'])) {
            $query->whereDate('created_at', '>=', $filters['from_date']);
        }
        if (!empty($filters['to_date'])) {
            $query->whereDate('created_at', '<=', $filters['to_date']);
        }
        return $query;
    }

    public function index(array $filters): array
    {
        $query = $this->filtered($filters);
        $counts = (clone $query)->select('status')->selectRaw('count(*) as count')->groupBy('status')->get();
        // Unknown currencies remain a separate bucket and must not be added to a known currency.
        $volumes = (clone $query)->select('sender_currency')->selectRaw('case when sender_currency is not null then sum(amount) end as amount,
            case when sender_currency is not null then sum(fee) end as fee,
            case when sender_currency is not null then sum(total) end as total')
            ->groupBy('sender_currency')->get();
        $page = $query->orderByDesc('created_at')->orderBy('kind')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20);
        return [
            'data' => $page->items(),
            'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
            'status_counts' => $counts,
            'volumes_by_currency' => $volumes,
        ];
    }

    public function export(array $filters): iterable
    {
        return $this->filtered($filters)->orderByDesc('created_at')->orderBy('kind')->orderByDesc('id')->cursor();
    }
}
