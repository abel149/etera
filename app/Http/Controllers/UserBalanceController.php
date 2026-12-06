<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Models\PaidUser;
use App\Models\ProformaInvoice;
use App\Models\Proforma;
use App\Models\User;

class UserBalanceController extends Controller
{
    /**
     * Page load — summary cards only (SQL aggregates, no row fetching).
     */
    public function index()
    {
        $user = Auth::user();
        $currentYear = date('Y');

        $summary = $this->computeSummary($user, $currentYear);

        // Aggregated agent balances for parent insurance users only
        $agents = collect();
        $companyTotals = [
            'pending_to_etera' => (float) ($summary['pending_to_etera'] ?? 0),
            'paid_to_etera'    => (float) ($summary['paid_to_etera'] ?? 0),
        ];

        if ($user->role === 'insurance') {
            $agentUsers = User::where('parent_insurance_id', $user->id)
                ->where('role', 'insurance_agent')
                ->select(['id', 'name', 'phone_number'])
                ->orderBy('name')
                ->get();

            if ($agentUsers->isNotEmpty()) {
                $agentIds = $agentUsers->pluck('id');

                // Batch: all insured proformas for all agents — 1 query
                $allAgentProformaRows = Proforma::where('insured', 1)
                    ->whereIn('poster_id', $agentIds)
                    ->select(['id', 'poster_id'])
                    ->get();

                $proformasByAgent    = $allAgentProformaRows->groupBy('poster_id');
                $allAgentProformaIds = $allAgentProformaRows->pluck('id');

                // Batch: latest invoice per proforma for all agents — MAX(id) dedup in SQL
                $allAgentInvoices = ProformaInvoice::whereIn('id',
                        ProformaInvoice::whereIn('proforma_id', $allAgentProformaIds)
                            ->selectRaw('MAX(id)')
                            ->groupBy('proforma_id'))
                    ->select(['proforma_id', 'total_amount', 'is_paid', 'created_at'])
                    ->get()
                    ->keyBy('proforma_id');

                $agents = $agentUsers->map(function ($agent) use ($proformasByAgent, $allAgentInvoices) {
                    $pending = 0.0;
                    $paid    = 0.0;

                    foreach ($proformasByAgent->get($agent->id, collect()) as $row) {
                        $inv = $allAgentInvoices->get($row->id);
                        if (!$inv) continue;
                        $amount = abs((float) $inv->total_amount);
                        if ($inv->is_paid) $paid += $amount;
                        else $pending += $amount;
                    }

                    return [
                        'id'               => $agent->id,
                        'name'             => $agent->name,
                        'phone_number'     => $agent->phone_number,
                        'pending_to_etera' => $pending,
                        'paid_to_etera'    => $paid,
                    ];
                });
            }

            $companyTotals['pending_to_etera'] += (float) $agents->sum('pending_to_etera');
            $companyTotals['paid_to_etera']    += (float) $agents->sum('paid_to_etera');
        }

        // Role-based view
        if (in_array($user->role, ['insurance', 'insurance_agent'])) {
            return view('insurance.balance', compact('user', 'summary', 'agents', 'companyTotals'));
        } elseif ($user->role === 'operator') {
            return view('operator.balance', compact('user', 'summary'));
        } else {
            return view('spare-part.balance', compact('user', 'summary'));
        }
    }

    /**
     * AJAX endpoint — paginated transactions (10 per page).
     */
    public function transactions(Request $request)
    {
        $user = Auth::user();
        $currentYear = date('Y');
        $page = max(1, (int) $request->get('page', 1));
        $perPage = 10;

        // Cache the full sorted list for 60s — Show More clicks reuse it instead of re-querying
        $cacheKey = "balance_tx_{$user->id}_{$currentYear}";
        $allMapped = Cache::remember($cacheKey, 60, function () use ($user, $currentYear) {
            return $this->buildTransactions($user, $currentYear)
                ->sortByDesc('date')
                ->values()
                ->map(function ($t) use ($user) {
                    return [
                        'date'          => $t['date']->copy()->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i:s'),
                        'type'          => $t['type'],
                        'reference'     => $t['reason'],
                        'user'          => $user->name ?? '',
                        'amount'        => $t['amount'],
                        'is_paid'       => $t['is_paid'],
                        'sku'           => $t['sku'] ?? null,
                        'file_number'   => $t['file_number'] ?? null,
                        'license_plate' => $t['license_plate'] ?? null,
                    ];
                })->values()->all(); // plain array for serialization
        });

        $allMapped = collect($allMapped);
        $total = $allMapped->count();
        $items = $allMapped->forPage($page, $perPage)->values();

        return response()->json([
            'data'     => $items,
            'total'    => $total,
            'page'     => $page,
            'has_more' => ($page * $perPage) < $total,
        ]);
    }

    /**
     * Summary via SQL aggregates — no row fetching, just SUM queries.
     */
    private function computeSummary($user, $currentYear)
    {
        // Commission aggregates
        $commPending = (float) PaidUser::where('user_id', $user->id)
            ->whereYear('created_at', $currentYear)
            ->where('is_paid', false)
            ->sum('amount');

        $commPaid = (float) PaidUser::where('user_id', $user->id)
            ->whereYear('created_at', $currentYear)
            ->where('is_paid', true)
            ->sum('amount');

        $summary = [
            'pending_from_etera'      => abs($commPending),
            'paid_from_etera'         => abs($commPaid),
            'total_earned_from_etera' => abs($commPending) + abs($commPaid),
            'pending_to_etera'        => 0,
            'paid_to_etera'           => 0,
            'total_paid_to_etera'     => 0,
            'wallet_balance'          => $user->wallet_balance,
        ];

        // Invoice aggregates (only for roles that have outgoing invoices)
        if (in_array($user->role, ['garage', 'insurance', 'insurance_agent'])) {
            $insuredFlag = $user->role === 'garage' ? 0 : 1;

            $proformaIds = Proforma::where('insured', $insuredFlag)
                ->where('poster_id', $user->id)
                ->pluck('id');

            if ($proformaIds->isNotEmpty()) {
                // Latest invoice per proforma
                $latestInvoiceIds = ProformaInvoice::whereIn('proforma_id', $proformaIds)
                    ->selectRaw('MAX(id) as id')
                    ->groupBy('proforma_id')
                    ->pluck('id');

                $invPending = (float) ProformaInvoice::whereIn('id', $latestInvoiceIds)
                    ->where('is_paid', false)
                    ->sum('total_amount');

                $invPaid = (float) ProformaInvoice::whereIn('id', $latestInvoiceIds)
                    ->where('is_paid', true)
                    ->sum('total_amount');

                $summary['pending_to_etera']    = abs($invPending);
                $summary['paid_to_etera']       = abs($invPaid);
                $summary['total_paid_to_etera'] = abs($invPending) + abs($invPaid);
            }
        }

        if (in_array($user->role, ['shop', 'operator'])) {
            $summary['pending_to_etera'] = 0;
            $summary['paid_to_etera'] = 0;
            $summary['total_paid_to_etera'] = 0;
        }

        return $summary;
    }

    /**
     * Merge commissions + invoices into a single collection for pagination.
     */
    private function buildTransactions($user, $currentYear)
    {
        $transactions = collect();

        // 1. Commissions from Etera (Incoming +)
        $paidUsers = PaidUser::where('user_id', $user->id)
            ->whereYear('created_at', $currentYear)
            ->select(['created_at', 'amount', 'is_paid'])
            ->get();

        foreach ($paidUsers as $p) {
            $transactions->push([
                'date'    => $p->created_at,
                'type'    => 'commission',
                'reason'  => 'Commission',
                'amount'  => abs((float) $p->amount),
                'is_paid' => $p->is_paid,
                'flow'    => 'in',
            ]);
        }

        // 2. Outgoing Invoices
        if (in_array($user->role, ['garage', 'insurance', 'insurance_agent'])) {
            $insuredFlag = $user->role === 'garage' ? 0 : 1;

            $proformaIds = Proforma::where('insured', $insuredFlag)
                ->where('poster_id', $user->id)
                ->pluck('id');

            $invoices = ProformaInvoice::whereIn('id',
                    ProformaInvoice::whereIn('proforma_id', $proformaIds)
                        ->selectRaw('MAX(id)')
                        ->groupBy('proforma_id'))
                ->select(['proforma_id', 'total_amount', 'is_paid', 'created_at', 'sku'])
                ->orderByDesc('created_at')
                ->get();

            $proformasById = Proforma::whereIn('id', $invoices->pluck('proforma_id'))
                ->get(['id', 'file_number', 'license_plate_number'])
                ->keyBy('id');

            foreach ($invoices as $inv) {
                $transactions->push([
                    'date'          => $inv->created_at,
                    'type'          => 'invoice',
                    'reason'        => $user->role === 'insurance' ? 'Insured Proforma Invoice' : 'Invoice to Etera',
                    'amount'        => -abs((float) $inv->total_amount),
                    'is_paid'       => $inv->is_paid,
                    'flow'          => 'out',
                    'sku'           => $inv->sku,
                    'file_number'   => $proformasById[$inv->proforma_id]->file_number ?? null,
                    'license_plate' => $proformasById[$inv->proforma_id]->license_plate_number ?? null,
                ]);
            }
        }

        return $transactions;
    }
}
