<?php

namespace App\Http\Controllers\Admin;

use App\Services\Admin\TransferManagementService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransferManagementController extends AdminController
{
    private function filters(Request $request): array
    {
        return $request->validate([
            'kind' => ['nullable', Rule::in(['wallet', 'office', 'external'])],
            'status' => ['nullable', 'string', 'max:50'],
            'sender_currency' => ['nullable', 'string', 'size:3'],
            'recipient_currency' => ['nullable', 'string', 'size:3'],
            'search' => ['nullable', 'string', 'max:150'],
            'sender' => ['nullable', 'string', 'max:150'],
            'recipient' => ['nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:150'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    public function index(Request $request, TransferManagementService $service)
    {
        return response()->json($service->index($this->filters($request)));
    }

    public function export(Request $request, TransferManagementService $service)
    {
        $filters = $this->filters($request);
        $columns = ['reference', 'kind', 'sender', 'recipient', 'sender_country', 'recipient_country',
            'sender_currency', 'amount', 'fee', 'total', 'recipient_currency', 'recipient_amount',
            'exchange_rate', 'provider', 'status', 'collection_status', 'created_at'];
        return response()->streamDownload(function () use ($service, $filters, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $columns, ',', '"', '');
            foreach ($service->export($filters) as $row) {
                $values = [];
                foreach ($columns as $column) {
                    $value = (string) ($row->{$column} ?? '');
                    // Prevent spreadsheet formula execution in text fields.
                    if (!in_array($column, ['amount', 'fee', 'total', 'recipient_amount', 'exchange_rate'], true)
                        && preg_match('/^[\s]*[=+@-]/', $value)) {
                        $value = "'".$value;
                    }
                    $values[] = $value;
                }
                fputcsv($out, $values, ',', '"', '');
            }
            fclose($out);
        }, 'transfers.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
