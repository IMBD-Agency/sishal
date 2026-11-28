<?php

/**
 * Read-Only Sales Discrepancy Diagnostic Script
 * Compares Sell List (PosController@index) vs Dashboard / SuperAdminDashboard totals.
 *
 * Usage:
 *   php scripts/debug_sales_discrepancy.php
 *   php scripts/debug_sales_discrepancy.php --branch=2 --start=2026-11-01 --end=2026-11-28
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Parse CLI arguments
$options = getopt('', ['branch::', 'start::', 'end::']);
$branchArg = $options['branch'] ?? null;
$startDate = isset($options['start'])
    ? Carbon::parse($options['start'])->startOfDay()
    : Carbon::now()->startOfMonth()->startOfDay();
$endDate = isset($options['end'])
    ? Carbon::parse($options['end'])->endOfDay()
    : Carbon::now()->endOfDay();

$startStr = $startDate->format('Y-m-d H:i:s');
$endStr = $endDate->format('Y-m-d H:i:s');

echo "=================================================================\n";
echo " SALES DISCREPANCY DIAGNOSTIC (READ-ONLY)\n";
echo " Period: {$startStr}  to  {$endStr}\n";
echo "=================================================================\n\n";

$branchesQuery = DB::table('branches')->where('status', 'active')->select('id', 'name');
if ($branchArg !== null && is_numeric($branchArg)) {
    $branchesQuery->where('id', (int) $branchArg);
}
$branches = $branchesQuery->get();

if ($branches->isEmpty()) {
    echo "No matching active branches found.\n";
    exit(0);
}

foreach ($branches as $branch) {
    $bId = (int) $branch->id;
    echo "-----------------------------------------------------------------\n";
    echo "Branch #{$bId}: {$branch->name}\n";
    echo "-----------------------------------------------------------------\n";

    // ---------------------------------------------------------
    // A. SELL LIST (PosController@index + table.blade.php:518)
    // ---------------------------------------------------------
    $posItemIdsQuery = DB::table('pos_items')
        ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
        ->whereNull('pos_items.parent_item_id')
        ->where('pos.branch_id', $bId)
        ->whereBetween('pos.sale_date', [$startStr, $endStr]);

    $sellListPosItemsAmt = (float) (clone $posItemIdsQuery)->sum('pos_items.total_price');

    $filteredPosIds = (clone $posItemIdsQuery)->distinct()->pluck('pos.id')->toArray();
    $filteredItemIds = (clone $posItemIdsQuery)->pluck('pos_items.id')->toArray();

    $sellListSaleTotals = empty($filteredPosIds) ? null : DB::table('pos')
        ->join('invoices', 'pos.invoice_id', '=', 'invoices.id')
        ->whereIn('pos.id', $filteredPosIds)
        ->selectRaw('
            COALESCE(SUM(pos.vat_amount), 0) as total_vat,
            COALESCE(SUM(pos.exchange_amount), 0) as total_exchange
        ')
        ->first();

    $sellListReturnTotals = empty($filteredItemIds) ? null : DB::table('sale_return_items')
        ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
        ->whereIn('sale_return_items.sale_item_id', $filteredItemIds)
        ->selectRaw("
            COALESCE(SUM(CASE WHEN sale_returns.refund_type != 'exchange' THEN sale_return_items.total_price ELSE 0 END), 0) as reg_ret_amt,
            COALESCE(SUM(CASE WHEN sale_returns.refund_type = 'exchange' THEN sale_return_items.total_price ELSE 0 END), 0) as exch_ret_amt
        ")
        ->first();

    $sellListExchGlobalDisc = empty($filteredPosIds) ? 0.0 : (float) DB::table('pos_exchanges')
        ->whereIn('original_pos_id', $filteredPosIds)
        ->where('status', 'completed')
        ->sum('discount_amount');

    $sellListExchItemDisc = empty($filteredPosIds) ? 0.0 : (float) (DB::table('pos_exchange_items')
        ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
        ->whereIn('pos_exchanges.original_pos_id', $filteredPosIds)
        ->where('pos_exchange_items.type', 'new')
        ->where('pos_exchanges.status', 'completed')
        ->selectRaw('SUM(GREATEST(0, (pos_exchange_items.quantity * pos_exchange_items.unit_price) - pos_exchange_items.total_price)) as item_disc')
        ->value('item_disc') ?? 0);

    $sellListReturnVat = empty($filteredItemIds) ? 0.0 : (float) (DB::table('sale_return_items')
        ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
        ->join('pos_items', 'sale_return_items.sale_item_id', '=', 'pos_items.id')
        ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
        ->whereIn('sale_return_items.sale_item_id', $filteredItemIds)
        ->where('sale_returns.refund_type', '!=', 'exchange')
        ->whereIn('sale_returns.status', ['processed', 'completed'])
        ->selectRaw('
            SUM(
                CASE WHEN pos_items.quantity > 0 THEN
                    (sale_return_items.returned_qty * (pos_items.total_price / pos_items.quantity)) *
                    (CASE
                        WHEN pos.vat_rate > 0 THEN (pos.vat_rate / 100)
                        WHEN (pos.sub_total - pos.discount) > 0 THEN (pos.vat_amount / (pos.sub_total - pos.discount))
                        ELSE 0
                    END)
                ELSE 0 END
            ) as returned_vat
        ')
        ->value('returned_vat') ?? 0);

    $slVat = max(0, (float) ($sellListSaleTotals->total_vat ?? 0) - $sellListReturnVat);
    $slExch = (float) ($sellListSaleTotals->total_exchange ?? 0);
    $slExchDisc = $sellListExchGlobalDisc + $sellListExchItemDisc;
    $slRegRet = (float) ($sellListReturnTotals->reg_ret_amt ?? 0);
    $slExchRet = (float) ($sellListReturnTotals->exch_ret_amt ?? 0);

    $sellListNetExclVat = max(0, $sellListPosItemsAmt - $slRegRet - $slExchRet + $slExch - $slExchDisc);
    $sellListNetInclVat = max(0, $sellListNetExclVat + $slVat);

    // ---------------------------------------------------------
    // B. DASHBOARD / SUPER ADMIN DASHBOARD
    // ---------------------------------------------------------
    $dashPosItemsAmt = (float) DB::table('pos_items')
        ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
        ->whereBetween('pos.sale_date', [$startStr, $endStr])
        ->where('pos.status', '!=', 'cancelled')
        ->whereNull('pos_items.parent_item_id')
        ->where('pos.branch_id', $bId)
        ->sum('pos_items.total_price');

    $dashExchAmtRaw = (float) DB::table('pos_exchange_items')
        ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
        ->whereBetween('pos_exchanges.exchange_date', [$startStr, $endStr])
        ->where('pos_exchanges.status', 'completed')
        ->where('pos_exchange_items.type', 'new')
        ->where('pos_exchanges.branch_id', $bId)
        ->sum('pos_exchange_items.total_price');

    $dashExchDisc = (float) DB::table('pos_exchanges')
        ->whereBetween('exchange_date', [$startStr, $endStr])
        ->where('status', 'completed')
        ->where('branch_id', $bId)
        ->sum('discount_amount');

    $dashExchNet = max(0, $dashExchAmtRaw - $dashExchDisc);

    $dashRetAmt = (float) DB::table('sale_returns')
        ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
        ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
        ->whereBetween('sale_returns.return_date', [$startStr, $endStr])
        ->where('sale_returns.status', '!=', 'rejected')
        ->where(function ($sq) use ($bId) {
            $sq->where(function ($bSq) use ($bId) {
                $bSq->where('sale_returns.return_to_type', 'branch')
                    ->where('sale_returns.return_to_id', $bId);
            })->orWhere(function ($pSq) use ($bId) {
                $pSq->whereNull('sale_returns.return_to_type')
                    ->where('pos.branch_id', $bId);
            })->orWhere('sale_returns.return_to_id', $bId);
        })
        ->sum('sale_return_items.total_price');

    $dashNet = max(0, ($dashPosItemsAmt + $dashExchNet) - $dashRetAmt);

    $diffExclVat = round($sellListNetExclVat - $dashNet, 2);
    $diffInclVat = round($sellListNetInclVat - $dashNet, 2);

    echo sprintf("  Sell List Gross Items      : %12.2f\n", $sellListPosItemsAmt);
    echo sprintf("  Sell List Returns (Reg+Ex) : %12.2f (Reg: %.2f, Exch: %.2f)\n", $slRegRet + $slExchRet, $slRegRet, $slExchRet);
    echo sprintf("  Sell List Exchange Net     : %12.2f (Exch: %.2f - Disc: %.2f [Global: %.2f, Item: %.2f])\n", $slExch - $slExchDisc, $slExch, $slExchDisc, $sellListExchGlobalDisc, $sellListExchItemDisc);
    echo sprintf("  Sell List Net VAT          : %12.2f\n", $slVat);
    echo sprintf("  Sell List Total (Excl VAT) : %12.2f\n", $sellListNetExclVat);
    echo sprintf("  Sell List Total (Incl VAT) : %12.2f\n", $sellListNetInclVat);
    echo "  ---\n";
    echo sprintf("  Dashboard Gross Items      : %12.2f\n", $dashPosItemsAmt);
    echo sprintf("  Dashboard Exchange Net     : %12.2f (Items: %.2f - Disc: %.2f)\n", $dashExchNet, $dashExchAmtRaw, $dashExchDisc);
    echo sprintf("  Dashboard Returns          : %12.2f\n", $dashRetAmt);
    echo sprintf("  Dashboard Total            : %12.2f\n", $dashNet);
    echo "  ---\n";
    echo sprintf("  DIFF (SellList Excl VAT - Dash): %+10.2f\n", $diffExclVat);
    echo sprintf("  DIFF (SellList Incl VAT - Dash): %+10.2f\n\n", $diffInclVat);

    // ---------------------------------------------------------
    // C. ROOT-CAUSE BREAKDOWN FOR THIS BRANCH
    // ---------------------------------------------------------
    // 1. Cancelled POS sales in period
    $cancelledPos = DB::table('pos')
        ->join('pos_items', 'pos.id', '=', 'pos_items.pos_sale_id')
        ->where('pos.branch_id', $bId)
        ->whereBetween('pos.sale_date', [$startStr, $endStr])
        ->where('pos.status', 'cancelled')
        ->whereNull('pos_items.parent_item_id')
        ->select('pos.id', 'pos.sale_number', 'pos.sale_date', DB::raw('SUM(pos_items.total_price) as amt'))
        ->groupBy('pos.id', 'pos.sale_number', 'pos.sale_date')
        ->get();

    if ($cancelledPos->isNotEmpty()) {
        echo "  [1] Cancelled POS Sales (included in Sell List, excluded in Dashboard):\n";
        foreach ($cancelledPos as $row) {
            echo "      - POS #{$row->id} ({$row->sale_number}) | Date: {$row->sale_date} | Amt: {$row->amt}\n";
        }
    }

    // 2. POS without valid Invoice (excluded from Sell List saleTotals join)
    $noInvoicePos = DB::table('pos')
        ->leftJoin('invoices', 'pos.invoice_id', '=', 'invoices.id')
        ->where('pos.branch_id', $bId)
        ->whereBetween('pos.sale_date', [$startStr, $endStr])
        ->whereNull('invoices.id')
        ->select('pos.id', 'pos.sale_number', 'pos.exchange_amount', 'pos.vat_amount')
        ->get();

    if ($noInvoicePos->isNotEmpty()) {
        echo "  [2] POS Sales missing Invoice (dropped from Sell List exchange/VAT):\n";
        foreach ($noInvoicePos as $row) {
            echo "      - POS #{$row->id} ({$row->sale_number}) | ExchAmt: {$row->exchange_amount} | VAT: {$row->vat_amount}\n";
        }
    }

    // 3. Rejected Sale Returns (included in Sell List returns, excluded in Dashboard)
    if (!empty($filteredItemIds)) {
        $rejectedReturns = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->whereIn('sale_return_items.sale_item_id', $filteredItemIds)
            ->where('sale_returns.status', 'rejected')
            ->select('sale_returns.id', 'sale_returns.return_date', 'sale_returns.refund_type', DB::raw('SUM(sale_return_items.total_price) as amt'))
            ->groupBy('sale_returns.id', 'sale_returns.return_date', 'sale_returns.refund_type')
            ->get();

        if ($rejectedReturns->isNotEmpty()) {
            echo "  [3] Rejected Sale Returns (subtracted in Sell List, ignored in Dashboard):\n";
            foreach ($rejectedReturns as $row) {
                echo "      - Return #{$row->id} ({$row->refund_type}) | Date: {$row->return_date} | Amt: {$row->amt}\n";
            }
        }
    }

    // 4. Cross-Date Returns:
    // 4a. Sale in period, Return OUTSIDE period (subtracted in Sell List, NOT in Dashboard)
    if (!empty($filteredItemIds)) {
        $crossDateRetOut = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->join('pos_items', 'sale_return_items.sale_item_id', '=', 'pos_items.id')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->whereIn('sale_return_items.sale_item_id', $filteredItemIds)
            ->where('sale_returns.status', '!=', 'rejected')
            ->where(function ($q) use ($startStr, $endStr) {
                $q->where('sale_returns.return_date', '<', $startStr)
                  ->orWhere('sale_returns.return_date', '>', $endStr);
            })
            ->select('sale_returns.id', 'pos.sale_number', 'pos.sale_date', 'sale_returns.return_date', DB::raw('SUM(sale_return_items.total_price) as amt'))
            ->groupBy('sale_returns.id', 'pos.sale_number', 'pos.sale_date', 'sale_returns.return_date')
            ->get();

        if ($crossDateRetOut->isNotEmpty()) {
            echo "  [4a] Cross-Date Returns (Sale in period, Return OUTSIDE period -> subtracted only in Sell List):\n";
            foreach ($crossDateRetOut as $row) {
                echo "      - Return #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ReturnDate: {$row->return_date} | Amt: {$row->amt}\n";
            }
        }
    }

    // 4b. Return IN period, Sale OUTSIDE period (subtracted in Dashboard, NOT in Sell List)
    $crossDateRetIn = DB::table('sale_returns')
        ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
        ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
        ->whereBetween('sale_returns.return_date', [$startStr, $endStr])
        ->where('sale_returns.status', '!=', 'rejected')
        ->where(function ($sq) use ($bId) {
            $sq->where(function ($bSq) use ($bId) {
                $bSq->where('sale_returns.return_to_type', 'branch')
                    ->where('sale_returns.return_to_id', $bId);
            })->orWhere(function ($pSq) use ($bId) {
                $pSq->whereNull('sale_returns.return_to_type')
                    ->where('pos.branch_id', $bId);
            })->orWhere('sale_returns.return_to_id', $bId);
        })
        ->where(function ($q) use ($startStr, $endStr) {
            $q->whereNull('pos.id')
              ->orWhere('pos.sale_date', '<', $startStr)
              ->orWhere('pos.sale_date', '>', $endStr);
        })
        ->select('sale_returns.id', 'pos.sale_number', 'pos.sale_date', 'sale_returns.return_date', DB::raw('SUM(sale_return_items.total_price) as amt'))
        ->groupBy('sale_returns.id', 'pos.sale_number', 'pos.sale_date', 'sale_returns.return_date')
        ->get();

    if ($crossDateRetIn->isNotEmpty()) {
        echo "  [4b] Cross-Date Returns (Return in period, Sale OUTSIDE period -> subtracted only in Dashboard):\n";
        foreach ($crossDateRetIn as $row) {
            echo "      - Return #{$row->id} | Sale: " . ($row->sale_number ?? 'N/A') . " (" . ($row->sale_date ?? 'N/A') . ") | ReturnDate: {$row->return_date} | Amt: {$row->amt}\n";
        }
    }

    // 5. Cross-Branch Returns (pos.branch_id != return branch)
    $crossBranchRet = DB::table('sale_returns')
        ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
        ->join('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
        ->where('sale_returns.status', '!=', 'rejected')
        ->where(function ($q) use ($bId) {
            $q->where('pos.branch_id', $bId)
              ->orWhere(function ($sq) use ($bId) {
                  $sq->where('sale_returns.return_to_type', 'branch')
                     ->where('sale_returns.return_to_id', $bId);
              });
        })
        ->where(function ($q) {
            $q->where('sale_returns.return_to_type', '!=', 'branch')
              ->orWhereColumn('pos.branch_id', '!=', 'sale_returns.return_to_id');
        })
        ->whereBetween('sale_returns.return_date', [$startStr, $endStr])
        ->select('sale_returns.id', 'pos.sale_number', 'pos.branch_id as pos_branch', 'sale_returns.return_to_type', 'sale_returns.return_to_id', DB::raw('SUM(sale_return_items.total_price) as amt'))
        ->groupBy('sale_returns.id', 'pos.sale_number', 'pos.branch_id', 'sale_returns.return_to_type', 'sale_returns.return_to_id')
        ->get();

    if ($crossBranchRet->isNotEmpty()) {
        echo "  [5] Cross-Branch / Warehouse Returns (Sell List uses pos.branch_id, Dashboard uses return_to_id):\n";
        foreach ($crossBranchRet as $row) {
            echo "      - Return #{$row->id} | Sale: {$row->sale_number} | POS Branch: {$row->pos_branch} | ReturnTo: {$row->return_to_type}#{$row->return_to_id} | Amt: {$row->amt}\n";
        }
    }

    // 6. Cross-Date Exchanges
    if (!empty($filteredPosIds)) {
        $crossDateExchOut = DB::table('pos_exchanges')
            ->join('pos', 'pos_exchanges.original_pos_id', '=', 'pos.id')
            ->whereIn('pos_exchanges.original_pos_id', $filteredPosIds)
            ->where('pos_exchanges.status', 'completed')
            ->where(function ($q) use ($startStr, $endStr) {
                $q->where('pos_exchanges.exchange_date', '<', $startStr)
                  ->orWhere('pos_exchanges.exchange_date', '>', $endStr);
            })
            ->select('pos_exchanges.id', 'pos.sale_number', 'pos.sale_date', 'pos_exchanges.exchange_date', 'pos_exchanges.total_new_amount', 'pos_exchanges.discount_amount')
            ->get();

        if ($crossDateExchOut->isNotEmpty()) {
            echo "  [6a] Cross-Date Exchanges (Sale in period, Exchange OUTSIDE period -> added only in Sell List):\n";
            foreach ($crossDateExchOut as $row) {
                echo "      - Exchange #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ExchDate: {$row->exchange_date} | NewAmt: {$row->total_new_amount} | Disc: {$row->discount_amount}\n";
            }
        }
    }

    $crossDateExchIn = DB::table('pos_exchanges')
        ->join('pos', 'pos_exchanges.original_pos_id', '=', 'pos.id')
        ->where('pos_exchanges.branch_id', $bId)
        ->where('pos_exchanges.status', 'completed')
        ->whereBetween('pos_exchanges.exchange_date', [$startStr, $endStr])
        ->where(function ($q) use ($startStr, $endStr) {
            $q->where('pos.sale_date', '<', $startStr)
              ->orWhere('pos.sale_date', '>', $endStr);
        })
        ->select('pos_exchanges.id', 'pos.sale_number', 'pos.sale_date', 'pos_exchanges.exchange_date', 'pos_exchanges.total_new_amount', 'pos_exchanges.discount_amount')
        ->get();

    if ($crossDateExchIn->isNotEmpty()) {
        echo "  [6b] Cross-Date Exchanges (Exchange in period, Sale OUTSIDE period -> added only in Dashboard):\n";
        foreach ($crossDateExchIn as $row) {
            echo "      - Exchange #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ExchDate: {$row->exchange_date} | NewAmt: {$row->total_new_amount} | Disc: {$row->discount_amount}\n";
        }
    }

    // 7. Double-Subtracted Exchange Item Discounts & pos.exchange_amount mismatch
    if ($sellListExchItemDisc > 0) {
        echo sprintf("  [7] Double-Subtracted Exchange Item Discount in Sell List: %.2f\n", $sellListExchItemDisc);
    }

    if (!empty($filteredPosIds)) {
        $exchMismatch = DB::table('pos')
            ->leftJoin(
                DB::raw('(SELECT original_pos_id, SUM(total_new_amount) as sum_exch_new FROM pos_exchanges WHERE status = "completed" GROUP BY original_pos_id) as pe'),
                'pos.id', '=', 'pe.original_pos_id'
            )
            ->whereIn('pos.id', $filteredPosIds)
            ->whereRaw('ABS(COALESCE(pos.exchange_amount, 0) - COALESCE(pe.sum_exch_new, 0)) > 0.01')
            ->select('pos.id', 'pos.sale_number', 'pos.exchange_amount', DB::raw('COALESCE(pe.sum_exch_new, 0) as sum_exch_new'))
            ->get();

        if ($exchMismatch->isNotEmpty()) {
            echo "  [8] pos.exchange_amount != SUM(pos_exchanges.total_new_amount):\n";
            foreach ($exchMismatch as $row) {
                echo "      - POS #{$row->id} ({$row->sale_number}) | pos.exchange_amount: {$row->exchange_amount} | pos_exchanges sum: {$row->sum_exch_new}\n";
            }
        }
    }

    echo "\n";
}

echo "Done.\n";
