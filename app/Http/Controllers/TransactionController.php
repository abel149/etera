<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Models\Transaction;
use App\Models\PaidUser;
use App\Models\ProformaInvoice;
use Carbon\Carbon;

class TransactionController extends Controller
{
    /**
     * Page load — server-side summary + filters, no transaction payload.
     */
    public function index(Request $request)
    {
        $filters = [
            'from'   => $request->from ?? '',
            'to'     => $request->to ?? '',
            'search' => $request->search ?? '',
        ];

        // Cache summary for 60s per filter combo — avoids full table scan on every page load
        $cacheKey = 'admin_tx_summary_' . md5(json_encode($filters));
        $cached = Cache::remember($cacheKey, 60, function () use ($request) {
            $allFiltered = $this->mapTransactions($this->buildFilteredQuery($request)->get());
            return [
                'summary'    => $this->computeSummary($allFiltered),
                'totalCount' => $allFiltered->count(),
            ];
        });

        $summary = $cached['summary'];
        $totalCount = $cached['totalCount'];

        return view('admin.transactions.index', [
            'summary'    => $summary,
            'totalCount' => $totalCount,
            'filters'    => $filters,
        ]);
    }

    /**
     * AJAX endpoint — paginated transactions (10 per page).
     */
    public function paginated(Request $request)
    {
        $page = max(1, (int) $request->get('page', 1));
        $perPage = 10;

        $query = $this->buildFilteredQuery($request);
        $total = $query->count();

        $transactionModels = $query
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $data = $this->mapTransactions($transactionModels);

        return response()->json([
            'data'     => $data->values(),
            'total'    => $total,
            'page'     => $page,
            'has_more' => ($page * $perPage) < $total,
        ]);
    }

    /**
     * Build the filtered query (shared by index + paginated).
     */
    private function buildFilteredQuery(Request $request)
    {
        $query = Transaction::with('user')
            ->orderBy('created_at', 'desc');

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', Carbon::parse($request->from)->startOfDay());
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', Carbon::parse($request->to)->endOfDay());
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * Map Eloquent models to the JS-ready array format.
     */
    private function mapTransactions($transactionModels)
    {
        // Batch-load PaidUser statuses
        $paidUserIds = $transactionModels
            ->where('reference_type', PaidUser::class)
            ->pluck('reference_id');

        $paidUsersMap = $paidUserIds->isNotEmpty()
            ? PaidUser::whereIn('id', $paidUserIds)->pluck('is_paid', 'id')
            : collect();

        // Batch-load latest ProformaInvoice statuses + SKU
        $proformaIds = $transactionModels
            ->where('reference_type', \App\Models\Proforma::class)
            ->pluck('reference_id');

        $invoicesMap = collect();
        $proformasMap = collect();

        if ($proformaIds->isNotEmpty()) {
            // Latest invoice per proforma (is_paid + sku)
            $invoicesMap = ProformaInvoice::whereIn('id',
                    ProformaInvoice::whereIn('proforma_id', $proformaIds)
                        ->selectRaw('MAX(id)')
                        ->groupBy('proforma_id'))
                ->select(['proforma_id', 'is_paid', 'sku'])
                ->get()
                ->keyBy('proforma_id');

            // Proforma details (file_number, license_plate)
            $proformasMap = \App\Models\Proforma::whereIn('id', $proformaIds)
                ->select(['id', 'file_number', 'license_plate_number'])
                ->get()
                ->keyBy('id');
        }

        return $transactionModels->map(function ($t) use ($paidUsersMap, $invoicesMap, $proformasMap) {
            $isPaid = null;
            $sku = null;
            $fileNumber = null;
            $licensePlate = null;

            if ($t->reference_type === PaidUser::class) {
                $isPaid = $paidUsersMap->get($t->reference_id);
            } elseif ($t->reference_type === \App\Models\Proforma::class) {
                $inv = $invoicesMap->get($t->reference_id);
                $pro = $proformasMap->get($t->reference_id);
                $isPaid = $inv->is_paid ?? null;
                $sku = $inv->sku ?? null;
                $fileNumber = $pro->file_number ?? null;
                $licensePlate = $pro->license_plate_number ?? null;
            }

            return [
                'date'          => $t->created_at->format('Y-m-d H:i:s'),
                'type'          => strtolower($t->type),
                'user'          => $t->user->name ?? 'N/A',
                'user_phone'    => $t->user->phone_number ?? null,
                'user_role'     => $t->user->role ?? null,
                'amount'        => (float) $t->amount,
                'reference'     => $t->description,
                'balance_after' => (float) $t->balance_after,
                'is_paid'       => $isPaid,
                'sku'           => $sku,
                'file_number'   => $fileNumber,
                'license_plate' => $licensePlate,
            ];
        });
    }

    /**
     * Compute summary from already-mapped transactions.
     */
    private function computeSummary($transactions)
    {
        $revenue = 0; $pendingInvoices = 0; $paidInvoices = 0;
        $pendingCom = 0; $paidCom = 0; $files = 0; $apps = 0;

        foreach ($transactions as $t) {
            if ($t['type'] === 'invoice' && $t['amount'] > 0) {
                $revenue += $t['amount'];
                $t['is_paid'] ? $paidInvoices += $t['amount'] : $pendingInvoices += $t['amount'];
                if ($t['user_role'] === 'insurance') $files++;
                else $apps++;
            }
            if ($t['type'] === 'commission') {
                $val = abs($t['amount']);
                if ($t['is_paid'] === true) $paidCom += $val;
                elseif ($t['is_paid'] === false) $pendingCom += $val;
            }
        }

        return [
            'revenue'          => $revenue,
            'paid_invoices'    => $paidInvoices,
            'pending_invoices' => $pendingInvoices,
            'pending_com'      => $pendingCom,
            'paid_com'         => $paidCom,
            'files'            => $files,
            'apps'             => $apps,
            'net'              => $revenue - $paidCom,
        ];
    }
}
