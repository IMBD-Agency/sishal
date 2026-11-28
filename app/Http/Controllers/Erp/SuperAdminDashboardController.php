<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Branch;
use App\Models\GeneralSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class SuperAdminDashboardController extends Controller
{
    private function checkSuperAdminAccess()
    {
        if (!auth()->check() || !auth()->user()->hasRole('Super Admin')) {
            abort(403, 'Unauthorized action. Super Admin access required.');
        }
    }

    const CACHE_VERSION = 'v41';

    public static function clearCache()
    {
        $ranges = ['this_month', 'today', 'this_quarter', 'this_year', 'week'];
        $branches = Branch::pluck('id')->push('all')->push(0)->toArray();
        
        foreach ($branches as $bId) {
            foreach ($ranges as $r) {
                Cache::forget("super_admin_dash_" . self::CACHE_VERSION . "_{$bId}_{$r}");
                Cache::forget("super_admin_dash_" . self::CACHE_VERSION . "_{$bId}_{$r}_summary");
                Cache::forget("super_admin_dash_" . self::CACHE_VERSION . "_{$bId}_{$r}_statements");
                Cache::forget("super_admin_dash_v40_{$bId}_{$r}");
                Cache::forget("super_admin_dash_v39_{$bId}_{$r}");
                Cache::forget("super_admin_dash_v37_{$bId}_{$r}");
                Cache::forget("super_admin_dash_v36_{$bId}_{$r}");
                Cache::forget("super_admin_dash_v35_{$bId}_{$r}");
            }
        }
    }

    public function index(Request $request)
    {
        $this->checkSuperAdminAccess();

        $selectedBranchId = $request->get('branch_id', 'all');
        $dateRange = $request->get('range', 'today');

        $branches = Branch::where('status', 'active')->select('id', 'name')->get();
        $siteTitle = GeneralSetting::value('site_title') ?? 'ERP SaaS';

        // Provide lightweight placeholder structure for instant initial page delivery with skeleton loaders
        $dashboardData = [
            'todaySalesBranchWise' => ['branches' => [], 'total' => ['today_qty' => 0, 'today_amount' => 0, 'month_qty' => 0, 'month_amount' => 0]],
            'sixDaysSalesChart' => ['labels' => [], 'amounts' => [], 'quantities' => []],
            'topSellingProducts' => [],
            'branchSalesStatement' => ['months' => [], 'rows' => [], 'totals' => ['months' => [], 'year_total' => 0, 'total_value' => 0, 'total_profit' => 0, 'profit_pct' => 0, 'markup_pct' => 0]],
            'grossSalesStatement' => ['months' => [], 'rows' => []],
            'expenseStatement' => ['months' => [], 'branches' => [], 'total' => ['months' => [], 'year_total' => 0]],
        ];

        return view('erp.super_admin_dashboard', array_merge($dashboardData, [
            'branches' => $branches,
            'selectedBranchId' => $selectedBranchId,
            'dateRange' => $dateRange,
            'siteTitle' => $siteTitle
        ]));
    }

    public function getData(Request $request)
    {
        $this->checkSuperAdminAccess();

        $selectedBranchId = $request->get('branch_id', 'all');
        $dateRange = $request->get('range', 'today');
        $section = $request->get('section', 'all'); // 'summary', 'statements', or 'all'

        if ($request->boolean('refresh')) {
            $baseKey = "super_admin_dash_" . self::CACHE_VERSION . "_{$selectedBranchId}_{$dateRange}";
            Cache::forget($baseKey);
            Cache::forget("{$baseKey}_summary");
            Cache::forget("{$baseKey}_statements");
        }

        $branches = Branch::where('status', 'active')->select('id', 'name')->get();
        $dashboardData = $this->fetchDashboardData($selectedBranchId, $dateRange, $branches, $section);

        return response()->json([
            'success' => true,
            'data' => $dashboardData
        ]);
    }

    /**
     * High-Performance Cache-Wrapped Dashboard Data Retrieval
     */
    private function fetchDashboardData($selectedBranchId, $dateRange, $branches, $section = 'all')
    {
        $baseKey = "super_admin_dash_" . self::CACHE_VERSION . "_{$selectedBranchId}_{$dateRange}";

        if ($section === 'summary') {
            return Cache::remember("{$baseKey}_summary", 1800, function () use ($selectedBranchId, $dateRange, $branches) {
                return [
                    'todaySalesBranchWise' => $this->getTodaySalesBranchWise($branches, $selectedBranchId, $dateRange),
                    'sixDaysSalesChart' => $this->getSixDaysSalesChart($selectedBranchId),
                    'topSellingProducts' => $this->getTopSellingProducts($selectedBranchId, $dateRange),
                ];
            });
        }

        if ($section === 'statements') {
            return Cache::remember("{$baseKey}_statements", 1800, function () use ($selectedBranchId, $dateRange, $branches) {
                $monthsWindow = $this->getMonthsArrayForRange($dateRange);
                return [
                    'branchSalesStatement' => $this->getBranchSalesStatement($branches, $selectedBranchId, $monthsWindow, $dateRange),
                    'grossSalesStatement' => $this->getGrossSalesStatement($selectedBranchId, $monthsWindow, $dateRange),
                    'expenseStatement' => $this->getExpenseStatement($branches, $selectedBranchId, $monthsWindow),
                ];
            });
        }

        return Cache::remember($baseKey, 1800, function () use ($selectedBranchId, $dateRange, $branches) {
            $monthsWindow = $this->getMonthsArrayForRange($dateRange);

            return [
                'todaySalesBranchWise' => $this->getTodaySalesBranchWise($branches, $selectedBranchId, $dateRange),
                'sixDaysSalesChart' => $this->getSixDaysSalesChart($selectedBranchId),
                'topSellingProducts' => $this->getTopSellingProducts($selectedBranchId, $dateRange),
                'branchSalesStatement' => $this->getBranchSalesStatement($branches, $selectedBranchId, $monthsWindow, $dateRange),
                'grossSalesStatement' => $this->getGrossSalesStatement($selectedBranchId, $monthsWindow, $dateRange),
                'expenseStatement' => $this->getExpenseStatement($branches, $selectedBranchId, $monthsWindow),
            ];
        });
    }

    /**
     * Generate dynamic months array window based on Timeframe filter
     */
    private function getMonthsArrayForRange($dateRange)
    {
        $months = [];
        $now = Carbon::now();

        if ($dateRange === 'this_year') {
            // All months of current year
            $startOfYear = $now->copy()->startOfYear();
            for ($i = 0; $i < 12; $i++) {
                $dt = $startOfYear->copy()->addMonths($i);
                $months[] = [
                    'label' => $dt->format('F'),
                    'short' => $dt->format('M'),
                    'ym_code' => $dt->format('Y-m'),
                    'start' => $dt->copy()->startOfMonth()->format('Y-m-d H:i:s'),
                    'end' => $dt->copy()->endOfMonth()->format('Y-m-d H:i:s'),
                ];
            }
        } elseif ($dateRange === 'this_quarter') {
            // Months of current quarter
            $startOfQuarter = $now->copy()->startOfQuarter();
            for ($i = 0; $i < 3; $i++) {
                $dt = $startOfQuarter->copy()->addMonths($i);
                $months[] = [
                    'label' => $dt->format('F'),
                    'short' => $dt->format('M'),
                    'ym_code' => $dt->format('Y-m'),
                    'start' => $dt->copy()->startOfMonth()->format('Y-m-d H:i:s'),
                    'end' => $dt->copy()->endOfMonth()->format('Y-m-d H:i:s'),
                ];
            }
        } else {
            // Default 6 months window
            for ($i = 5; $i >= 0; $i--) {
                $dt = $now->copy()->subMonths($i);
                $months[] = [
                    'label' => $dt->format('F'),
                    'short' => $dt->format('M'),
                    'ym_code' => $dt->format('Y-m'),
                    'start' => $dt->copy()->startOfMonth()->format('Y-m-d H:i:s'),
                    'end' => $dt->copy()->endOfMonth()->format('Y-m-d H:i:s'),
                ];
            }
        }

        return $months;
    }

    /**
     * Get start and end datetime bounds for timeframe
     */
    private function getTimeframeBounds($dateRange)
    {
        $now = Carbon::now();
        switch ($dateRange) {
            case 'today':
                return [$now->copy()->startOfDay()->format('Y-m-d H:i:s'), $now->copy()->endOfDay()->format('Y-m-d H:i:s')];
            case 'this_quarter':
                return [$now->copy()->startOfQuarter()->format('Y-m-d H:i:s'), $now->copy()->endOfQuarter()->format('Y-m-d H:i:s')];
            case 'this_year':
                return [$now->copy()->startOfYear()->format('Y-m-d H:i:s'), $now->copy()->endOfYear()->format('Y-m-d H:i:s')];
            case 'this_month':
            default:
                return [$now->copy()->startOfMonth()->format('Y-m-d H:i:s'), $now->copy()->endOfMonth()->format('Y-m-d H:i:s')];
        }
    }

    /**
     * Section 1: Today's Sales — Branch Wise (Unified with Invoices, Returns & Exchanges)
     */
    private function getTodaySalesBranchWise($branches, $selectedBranchId, $dateRange)
    {
        $todayStart = Carbon::today()->startOfDay()->format('Y-m-d H:i:s');
        $todayEnd = Carbon::today()->endOfDay()->format('Y-m-d H:i:s');
        [$startBound, $endBound] = $this->getTimeframeBounds($dateRange);

        $activeBranches = $branches;
        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $activeBranches = $branches->where('id', (int)$selectedBranchId);
        }

        // 1. Today Net POS Sales Amount (Pure Product Revenue: Gross Items + Exchanges - Returns)
        $todayPosAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->whereBetween('pos.sale_date', [$todayStart, $todayEnd])
            ->where('pos.status', '!=', 'cancelled')
            ->whereNull('pos_items.parent_item_id')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos.branch_id, COALESCE(SUM(pos_items.total_price), 0) as today_amount')
            ->groupBy('pos.branch_id')
            ->pluck('today_amount', 'pos.branch_id');

        // 1b. Gross Today POS Sales Qty (Physical pieces: single items + combo child items)
        $todayPosQtyAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->whereBetween('pos.sale_date', [$todayStart, $todayEnd])
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos.branch_id, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity
                    WHEN (products.type != "combo" OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity
                    ELSE 0
                END
            ), 0) as today_qty')
            ->groupBy('pos.branch_id')
            ->pluck('today_qty', 'pos.branch_id');

        // 1c. Today POS Exchanges (New Items Added: Qty & Amount)
        $todayExchangeAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->whereBetween('pos_exchanges.exchange_date', [$todayStart, $todayEnd])
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos_exchanges.branch_id, COALESCE(SUM(pos_exchange_items.quantity), 0) as exch_qty, COALESCE(SUM(pos_exchange_items.total_price), 0) as exch_amount')
            ->groupBy('pos_exchanges.branch_id')
            ->get()
            ->keyBy('branch_id');

        $todayExchangeDiscounts = DB::table('pos_exchanges')
            ->whereBetween('exchange_date', [$todayStart, $todayEnd])
            ->where('status', 'completed')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('branch_id, COALESCE(SUM(discount_amount), 0) as total_discount')
            ->groupBy('branch_id')
            ->pluck('total_discount', 'branch_id');

        // 1d. Today Sale Returns (Qty & Amount)
        $todayReturnAggregates = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->whereBetween('sale_returns.return_date', [$todayStart, $todayEnd])
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw('COALESCE(CASE WHEN sale_returns.return_to_type = "branch" THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id) as branch_id, COALESCE(SUM(sale_return_items.returned_qty), 0) as ret_qty, COALESCE(SUM(sale_return_items.total_price), 0) as ret_amount')
            ->groupBy(DB::raw('COALESCE(CASE WHEN sale_returns.return_to_type = "branch" THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id)'))
            ->get()
            ->keyBy('branch_id');

        // 2. Period Net POS Sales Amount (Pure Product Revenue: Gross Items + Exchanges - Returns)
        $periodPosAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->where('pos.sale_date', '>=', $startBound)
            ->where('pos.sale_date', '<=', $endBound)
            ->where('pos.status', '!=', 'cancelled')
            ->whereNull('pos_items.parent_item_id')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos.branch_id, COALESCE(SUM(pos_items.total_price), 0) as month_amount')
            ->groupBy('pos.branch_id')
            ->pluck('month_amount', 'pos.branch_id');

        // 2b. Gross Period POS Sales Qty (Physical pieces: single items + combo child items)
        $periodPosQtyAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startBound)
            ->where('pos.sale_date', '<=', $endBound)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos.branch_id, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity
                    WHEN (products.type != "combo" OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity
                    ELSE 0
                END
            ), 0) as month_qty')
            ->groupBy('pos.branch_id')
            ->pluck('month_qty', 'pos.branch_id');

        // 2c. Period POS Exchanges (New Items Added: Qty & Amount)
        $periodExchangeAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startBound)
            ->where('pos_exchanges.exchange_date', '<=', $endBound)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos_exchanges.branch_id, COALESCE(SUM(pos_exchange_items.quantity), 0) as exch_qty, COALESCE(SUM(pos_exchange_items.total_price), 0) as exch_amount')
            ->groupBy('pos_exchanges.branch_id')
            ->get()
            ->keyBy('branch_id');

        $periodExchangeDiscounts = DB::table('pos_exchanges')
            ->where('exchange_date', '>=', $startBound)
            ->where('exchange_date', '<=', $endBound)
            ->where('status', 'completed')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('branch_id, COALESCE(SUM(discount_amount), 0) as total_discount')
            ->groupBy('branch_id')
            ->pluck('total_discount', 'branch_id');

        // 2d. Period Sale Returns (Qty & Amount)
        $periodReturnAggregates = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startBound)
            ->where('sale_returns.return_date', '<=', $endBound)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw('COALESCE(CASE WHEN sale_returns.return_to_type = "branch" THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id) as branch_id, COALESCE(SUM(sale_return_items.returned_qty), 0) as ret_qty, COALESCE(SUM(sale_return_items.total_price), 0) as ret_amount')
            ->groupBy(DB::raw('COALESCE(CASE WHEN sale_returns.return_to_type = "branch" THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id)'))
            ->get()
            ->keyBy('branch_id');

        $result = [];
        $totalTodayQty = 0;
        $totalTodayAmount = 0;
        $totalMonthQty = 0;
        $totalMonthAmount = 0;

        foreach ($activeBranches as $b) {
            $todayGrossAmount = (float) ($todayPosAggregates->get($b->id) ?? 0);
            $grossTodayQty = (float) ($todayPosQtyAggregates->get($b->id) ?? 0);
            
            $todayExch = $todayExchangeAggregates->get($b->id);
            $todayExchQty = (float) ($todayExch->exch_qty ?? 0);
            $todayExchAmt = max(0, (float) ($todayExch->exch_amount ?? 0) - (float) ($todayExchangeDiscounts->get($b->id) ?? 0));
            
            $todayRet = $todayReturnAggregates->get($b->id);
            $todayRetQty = (float) ($todayRet->ret_qty ?? 0);
            $todayRetAmt = (float) ($todayRet->ret_amount ?? 0);

            $todayQty = max(0, ($grossTodayQty + $todayExchQty) - $todayRetQty);
            $todayAmount = max(0, ($todayGrossAmount + $todayExchAmt) - $todayRetAmt);

            $periodGrossAmount = (float) ($periodPosAggregates->get($b->id) ?? 0);
            $grossMonthQty = (float) ($periodPosQtyAggregates->get($b->id) ?? 0);
            
            $periodExch = $periodExchangeAggregates->get($b->id);
            $periodExchQty = (float) ($periodExch->exch_qty ?? 0);
            $periodExchAmt = max(0, (float) ($periodExch->exch_amount ?? 0) - (float) ($periodExchangeDiscounts->get($b->id) ?? 0));

            $periodRet = $periodReturnAggregates->get($b->id);
            $periodRetQty = (float) ($periodRet->ret_qty ?? 0);
            $periodRetAmt = (float) ($periodRet->ret_amount ?? 0);

            $monthQty = max(0, ($grossMonthQty + $periodExchQty) - $periodRetQty);
            $monthAmount = max(0, ($periodGrossAmount + $periodExchAmt) - $periodRetAmt);

            $totalTodayQty += $todayQty;
            $totalTodayAmount += $todayAmount;
            $totalMonthQty += $monthQty;
            $totalMonthAmount += $monthAmount;

            $result[] = [
                'branch_id' => $b->id,
                'branch_name' => $b->name,
                'today_qty' => $todayQty,
                'today_amount' => $todayAmount,
                'month_qty' => $monthQty,
                'month_amount' => $monthAmount,
            ];
        }

        return [
            'branches' => $result,
            'total' => [
                'today_qty' => $totalTodayQty,
                'today_amount' => $totalTodayAmount,
                'month_qty' => $totalMonthQty,
                'month_amount' => $totalMonthAmount,
            ]
        ];
    }

    /**
     * Section 2: 6 Days Sales Graph (Unified with Invoices, Returns & Exchanges)
     */
    private function getSixDaysSalesChart($selectedBranchId)
    {
        $startDate = Carbon::now()->subDays(5)->startOfDay()->format('Y-m-d H:i:s');
        $endDate = Carbon::now()->endOfDay()->format('Y-m-d H:i:s');

        // Daily Net POS item sales amount (Gross Items + Exchanges - Returns)
        $dailyPosAmount = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->whereNull('pos_items.parent_item_id')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('DATE(pos.sale_date) as sale_day, COALESCE(SUM(pos_items.total_price), 0) as total_amount')
            ->groupBy(DB::raw('DATE(pos.sale_date)'))
            ->pluck('total_amount', 'sale_day');

        // Gross daily POS sales qty (Physical pieces: single items + combo child items)
        $dailyPosQty = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('DATE(pos.sale_date) as sale_day, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity
                    WHEN (products.type != "combo" OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity
                    ELSE 0
                END
            ), 0) as total_qty')
            ->groupBy(DB::raw('DATE(pos.sale_date)'))
            ->pluck('total_qty', 'sale_day');

        // Daily POS Exchanges (New Items: Qty & Amount)
        $dailyExchanges = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('DATE(pos_exchanges.exchange_date) as exch_day, COALESCE(SUM(pos_exchange_items.quantity), 0) as exch_qty, COALESCE(SUM(pos_exchange_items.total_price), 0) as exch_amount')
            ->groupBy(DB::raw('DATE(pos_exchanges.exchange_date)'))
            ->get()
            ->keyBy('exch_day');

        $dailyExchangeDiscounts = DB::table('pos_exchanges')
            ->where('exchange_date', '>=', $startDate)
            ->where('exchange_date', '<=', $endDate)
            ->where('status', 'completed')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('DATE(exchange_date) as exch_day, COALESCE(SUM(discount_amount), 0) as total_discount')
            ->groupBy(DB::raw('DATE(exchange_date)'))
            ->pluck('total_discount', 'exch_day');

        // Daily sale returns (Qty & Amount)
        $dailyReturns = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw('DATE(sale_returns.return_date) as return_day, COALESCE(SUM(sale_return_items.returned_qty), 0) as ret_qty, COALESCE(SUM(sale_return_items.total_price), 0) as ret_amount')
            ->groupBy(DB::raw('DATE(sale_returns.return_date)'))
            ->get()
            ->keyBy('return_day');

        $labels = [];
        $amounts = [];
        $quantities = [];

        for ($i = 5; $i >= 0; $i--) {
            $dateObj = Carbon::now()->subDays($i);
            $dayKey = $dateObj->toDateString();
            $labels[] = $dateObj->format('D (d M)');

            $grossAmt = (float) ($dailyPosAmount->get($dayKey) ?? 0);
            $exch = $dailyExchanges->get($dayKey);
            $exchQty = (float) ($exch->exch_qty ?? 0);
            $exchAmt = max(0, (float) ($exch->exch_amount ?? 0) - (float) ($dailyExchangeDiscounts->get($dayKey) ?? 0));

            $ret = $dailyReturns->get($dayKey);
            $retQty = (float) ($ret->ret_qty ?? 0);
            $retAmt = (float) ($ret->ret_amount ?? 0);

            $grossQty = (float) ($dailyPosQty->get($dayKey) ?? 0);

            $netAmt = max(0, ($grossAmt + $exchAmt) - $retAmt);

            $amounts[] = $netAmt;
            $quantities[] = (int) max(0, ($grossQty + $exchQty) - $retQty);
        }

        return [
            'labels' => $labels,
            'amounts' => $amounts,
            'quantities' => $quantities,
        ];
    }

    /**
     * Section 3: Top Selling Products (Net of Returns, Includes Exchanges, Filters by Timeframe)
     */
    private function getTopSellingProducts($selectedBranchId, $dateRange)
    {
        [$startBound, $endBound] = $this->getTimeframeBounds($dateRange);

        // 1. Gross sold per product from POS (Parent items only)
        $posItems = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->join('products', 'pos_items.product_id', '=', 'products.id')
            ->leftJoin('branches', 'pos.branch_id', '=', 'branches.id')
            ->whereNull('pos_items.parent_item_id')
            ->where('pos.sale_date', '>=', $startBound)
            ->where('pos.sale_date', '<=', $endBound)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos_items.product_id, products.name as product_name, products.image as product_image, branches.name as branch_name, COALESCE(SUM(pos_items.quantity), 0) as gross_qty, COALESCE(SUM(pos_items.total_price), SUM(pos_items.unit_price * pos_items.quantity), 0) as gross_amount')
            ->groupBy('pos_items.product_id', 'products.name', 'products.image', 'branches.name')
            ->get()
            ->keyBy('product_id');

        // 1b. Sold per product from POS Exchanges (New Items)
        $exchangeItems = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->join('products', 'pos_exchange_items.product_id', '=', 'products.id')
            ->leftJoin('branches', 'pos_exchanges.branch_id', '=', 'branches.id')
            ->where('pos_exchanges.exchange_date', '>=', $startBound)
            ->where('pos_exchanges.exchange_date', '<=', $endBound)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('pos_exchange_items.product_id, products.name as product_name, products.image as product_image, branches.name as branch_name, COALESCE(SUM(pos_exchange_items.quantity), 0) as exch_qty, COALESCE(SUM(pos_exchange_items.total_price * (1 - CASE WHEN pos_exchanges.total_new_amount > 0 THEN (pos_exchanges.discount_amount / pos_exchanges.total_new_amount) ELSE 0 END)), 0) as exch_amount')
            ->groupBy('pos_exchange_items.product_id', 'products.name', 'products.image', 'branches.name')
            ->get()
            ->keyBy('product_id');

        // 2. Returns per product in this timeframe
        $returnItems = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startBound)
            ->where('sale_returns.return_date', '<=', $endBound)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw('sale_return_items.product_id, COALESCE(SUM(sale_return_items.returned_qty), 0) as ret_qty, COALESCE(SUM(sale_return_items.total_price), 0) as ret_amount')
            ->groupBy('sale_return_items.product_id')
            ->get()
            ->keyBy('product_id');

        // Combine all distinct product IDs
        $allProductIds = $posItems->keys()->merge($exchangeItems->keys())->unique();

        $topItems = $allProductIds->map(function ($productId) use ($posItems, $exchangeItems, $returnItems) {
            $posItem = $posItems->get($productId);
            $exchItem = $exchangeItems->get($productId);
            $ret = $returnItems->get($productId);

            $productName = $posItem->product_name ?? ($exchItem->product_name ?? 'Unknown');
            $productImage = $posItem->product_image ?? ($exchItem->product_image ?? null);
            $branchName = $posItem->branch_name ?? ($exchItem->branch_name ?? 'Main Branch');

            $grossQty = (float) ($posItem->gross_qty ?? 0);
            $grossAmt = (float) ($posItem->gross_amount ?? 0);

            $exchQty = (float) ($exchItem->exch_qty ?? 0);
            $exchAmt = (float) ($exchItem->exch_amount ?? 0);

            $retQty = (float) ($ret->ret_qty ?? 0);
            $retAmt = (float) ($ret->ret_amount ?? 0);

            $netQty = max(0, ($grossQty + $exchQty) - $retQty);
            $netAmt = max(0, ($grossAmt + $exchAmt) - $retAmt);

            return [
                'product_name' => $productName,
                'product_image' => $productImage,
                'branch_name' => $branchName,
                'sold_qty' => $netQty,
                'sales_amount' => $netAmt,
            ];
        })
        ->filter(fn($item) => $item['sold_qty'] > 0)
        ->sortByDesc('sold_qty')
        ->values()
        ->take(10);

        return $topItems->map(function ($item, $index) {
            return [
                'rank' => $index + 1,
                'product' => $item['product_name'],
                'image' => $item['product_image'],
                'sold_qty' => (int) $item['sold_qty'],
                'sales_amount' => (float) $item['sales_amount'],
                'branch' => $item['branch_name'],
            ];
        });
    }

    /**
     * Section 4: Branch Sales Statement (Dynamic Month Columns, Unified with Invoices & Returns)
     */
    private function getBranchSalesStatement($branches, $selectedBranchId, $months, $dateRange = 'this_month')
    {
        $monthHeadings = array_column($months, 'label');
        $activeBranches = $branches;
        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $activeBranches = $branches->where('id', (int)$selectedBranchId);
        }

        $startDate = $months[0]['start'];
        $endDate = $months[count($months) - 1]['end'];

        // 1. Monthly POS Quantity Aggregates (Physical pieces: single items + combo child items)
        $monthlyBranchAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos.branch_id, DATE_FORMAT(pos.sale_date, '%Y-%m') as ym_code, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity
                    WHEN (products.type != 'combo' OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity
                    ELSE 0
                END
            ), 0) as monthly_qty")
            ->groupBy('pos.branch_id', DB::raw("DATE_FORMAT(pos.sale_date, '%Y-%m')"))
            ->get()
            ->groupBy('branch_id');

        // 1b. Monthly Exchange New Qty
        $monthlyExchangeAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos_exchanges.branch_id, DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m') as ym_code, COALESCE(SUM(pos_exchange_items.quantity), 0) as exch_qty")
            ->groupBy('pos_exchanges.branch_id', DB::raw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m')"))
            ->get()
            ->groupBy('branch_id');

        // 1c. Monthly Sales Return Qty
        $monthlyReturnAggregates = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id) as branch_id, DATE_FORMAT(sale_returns.return_date, '%Y-%m') as ym_code, COALESCE(SUM(sale_return_items.returned_qty), 0) as return_qty")
            ->groupBy(DB::raw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id)"), DB::raw("DATE_FORMAT(sale_returns.return_date, '%Y-%m')"))
            ->get()
            ->groupBy('branch_id');

        // 2. Branch Total Sales Value for the range (Pure Product Revenue: Gross Items + Exchanges - Returns)
        $branchGrossSalesValues = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->whereNull('pos_items.parent_item_id')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos.branch_id, COALESCE(SUM(pos_items.total_price), 0) as gross_value")
            ->groupBy('pos.branch_id')
            ->pluck('gross_value', 'pos.branch_id');

        $branchExchangeSalesValues = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos_exchanges.branch_id, COALESCE(SUM(pos_exchange_items.total_price), 0) as exch_value")
            ->groupBy('pos_exchanges.branch_id')
            ->pluck('exch_value', 'branch_id');

        $branchExchangeDiscounts = DB::table('pos_exchanges')
            ->where('exchange_date', '>=', $startDate)
            ->where('exchange_date', '<=', $endDate)
            ->where('status', 'completed')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('branch_id', (int)$selectedBranchId);
            })
            ->selectRaw('branch_id, COALESCE(SUM(discount_amount), 0) as total_discount')
            ->groupBy('branch_id')
            ->pluck('total_discount', 'branch_id');

        $branchReturnSalesValues = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id) as branch_id, COALESCE(SUM(sale_return_items.total_price), 0) as return_value")
            ->groupBy(DB::raw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id)"))
            ->pluck('return_value', 'branch_id');

        // 3. Branch Total POS COGS for the range (Physical items cost)
        $branchCogsValues = DB::table('pos')
            ->join('pos_items', 'pos.id', '=', 'pos_items.pos_sale_id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos.branch_id, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity * COALESCE(products.cost, 0)
                    WHEN (products.type != 'combo' OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity * COALESCE(products.cost, 0)
                    ELSE 0
                END
            ), 0) as total_cogs")
            ->groupBy('pos.branch_id')
            ->pluck('total_cogs', 'branch_id');

        // 3b. Branch Total Exchange New COGS
        $branchExchangeCogsValues = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->join('products', 'pos_exchange_items.product_id', '=', 'products.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("pos_exchanges.branch_id, COALESCE(SUM(pos_exchange_items.quantity * COALESCE(products.cost, 0)), 0) as exch_cogs")
            ->groupBy('pos_exchanges.branch_id')
            ->pluck('exch_cogs', 'branch_id');

        // 3c. Branch Total Returned COGS for the range
        $branchReturnCogsValues = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->join('products', 'sale_return_items.product_id', '=', 'products.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id) as branch_id, COALESCE(SUM(sale_return_items.returned_qty * COALESCE(products.cost, 0)), 0) as return_cogs")
            ->groupBy(DB::raw("COALESCE(CASE WHEN sale_returns.return_to_type = 'branch' THEN sale_returns.return_to_id ELSE NULL END, pos.branch_id, sale_returns.return_to_id)"))
            ->pluck('return_cogs', 'branch_id');

        // Cash-Basis Profit Calculations for the user's selected timeframe
        [$profitStartDate, $profitEndDate] = $this->getTimeframeBounds($dateRange);
        $cashProfitData = $this->calculateCashProfitData($profitStartDate, $profitEndDate, $selectedBranchId);
        $branchCashProfits = $cashProfitData['branch_profit'];

        $statementRows = [];
        $monthGrandTotals = array_fill(0, count($months), 0);
        $totalYearGrandTotal = 0;
        $totalGrandValue = 0;
        $totalGrandProfit = 0;
        $totalGrandCogs = 0;

        foreach ($activeBranches as $b) {
            $branchMonthlyData = $monthlyBranchAggregates->get($b->id) ?? collect();
            $mappedByMonth = $branchMonthlyData->keyBy('ym_code');

            $branchExchMonthlyData = $monthlyExchangeAggregates->get($b->id) ?? collect();
            $mappedExchByMonth = $branchExchMonthlyData->keyBy('ym_code');

            $branchReturnMonthlyData = $monthlyReturnAggregates->get($b->id) ?? collect();
            $mappedReturnByMonth = $branchReturnMonthlyData->keyBy('ym_code');

            $monthValues = [];
            $yearTotal = 0;

            foreach ($months as $mIdx => $mMeta) {
                $ymKey = $mMeta['ym_code'];
                $grossQty = (float) ($mappedByMonth->has($ymKey) ? $mappedByMonth->get($ymKey)->monthly_qty : 0);
                $exchQty = (float) ($mappedExchByMonth->has($ymKey) ? $mappedExchByMonth->get($ymKey)->exch_qty : 0);
                $retQty = (float) ($mappedReturnByMonth->has($ymKey) ? $mappedReturnByMonth->get($ymKey)->return_qty : 0);

                $netQty = max(0, ($grossQty + $exchQty) - $retQty);

                $monthValues[] = $netQty;
                $yearTotal += $netQty;
                $monthGrandTotals[$mIdx] += $netQty;
            }

            $grossVal = (float) ($branchGrossSalesValues->get($b->id) ?? 0);
            $exchVal = max(0, (float) ($branchExchangeSalesValues->get($b->id) ?? 0) - (float) ($branchExchangeDiscounts->get($b->id) ?? 0));
            $retVal = (float) ($branchReturnSalesValues->get($b->id) ?? 0);
            $netValue = max(0, ($grossVal + $exchVal) - $retVal);

            $branchCp = $branchCashProfits[$b->id] ?? null;
            $cashVal = (float) ($branchCp['collection'] ?? 0);
            $totalProfit = (float) ($branchCp['cash_profit'] ?? 0);
            $branchCogs = (float) ($branchCp['estimated_cogs'] ?? 0);
            $profitPct = $cashVal > 0 ? round(($totalProfit / $cashVal) * 100, 2) : 0;
            $markupPct = $branchCogs > 0 ? round(($totalProfit / $branchCogs) * 100, 2) : 0;

            $totalYearGrandTotal += $yearTotal;
            $totalGrandValue += $cashVal;
            $totalGrandProfit += $totalProfit;
            $totalGrandCogs += $branchCogs;

            $statementRows[] = [
                'branch' => $b->name,
                'months' => $monthValues,
                'year_total' => $yearTotal,
                'total_value' => $cashVal,
                'total_cost' => $branchCogs,
                'total_profit' => $totalProfit,
                'profit_pct' => $profitPct,
                'markup_pct' => $markupPct
            ];
        }

        if ($selectedBranchId === 'all') {
            $totalGrandValue = (float)($cashProfitData['total_product_collected'] ?? $totalGrandValue);
            $totalGrandProfit = (float)($cashProfitData['total_cash_profit'] ?? $totalGrandProfit);
            $totalGrandCogs = (float)($cashProfitData['total_estimated_cost'] ?? $totalGrandCogs);
        }

        $totalGrandProfitPct = $totalGrandValue > 0 ? round(($totalGrandProfit / $totalGrandValue) * 100, 2) : 0;
        $totalGrandMarkupPct = $totalGrandCogs > 0 ? round(($totalGrandProfit / $totalGrandCogs) * 100, 2) : 0;

        return [
            'months' => $monthHeadings,
            'rows' => $statementRows,
            'totals' => [
                'months' => $monthGrandTotals,
                'year_total' => $totalYearGrandTotal,
                'total_value' => $totalGrandValue,
                'total_cost' => $totalGrandCogs,
                'total_profit' => $totalGrandProfit,
                'profit_pct' => $totalGrandProfitPct,
                'markup_pct' => $totalGrandMarkupPct
            ]
        ];
    }

    /**
     * Section 5: Gross Sales Statement (Dynamic Month Columns, Unified with Invoices & Returns)
     */
    private function getGrossSalesStatement($selectedBranchId, $months, $dateRange = 'this_month')
    {
        $monthHeadings = array_column($months, 'label');

        $startDate = $months[0]['start'];
        $endDate = $months[count($months) - 1]['end'];

        // 1. Monthly Net POS Item Sales Amount (Pure Product Revenue: Gross Items + Exchange Items - Return Items)
        $salesAmountAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->whereNull('pos_items.parent_item_id')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos.sale_date, '%Y-%m') as ym_code, COALESCE(SUM(pos_items.total_price), 0) as month_amount")
            ->groupBy(DB::raw("DATE_FORMAT(pos.sale_date, '%Y-%m')"))
            ->pluck('month_amount', 'ym_code');

        $exchangeAmountAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m') as ym_code, COALESCE(SUM(pos_exchange_items.total_price), 0) as exch_amount")
            ->groupBy(DB::raw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m')"))
            ->pluck('exch_amount', 'ym_code');

        $exchangeDiscountAggregates = DB::table('pos_exchanges')
            ->where('exchange_date', '>=', $startDate)
            ->where('exchange_date', '<=', $endDate)
            ->where('status', 'completed')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(exchange_date, '%Y-%m') as ym_code, COALESCE(SUM(discount_amount), 0) as total_discount")
            ->groupBy(DB::raw("DATE_FORMAT(exchange_date, '%Y-%m')"))
            ->pluck('total_discount', 'ym_code');

        $returnAmountAggregates = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("DATE_FORMAT(sale_returns.return_date, '%Y-%m') as ym_code, COALESCE(SUM(sale_return_items.total_price), 0) as return_amount")
            ->groupBy(DB::raw("DATE_FORMAT(sale_returns.return_date, '%Y-%m')"))
            ->pluck('return_amount', 'ym_code');

        // 2. Gross POS Sales Qty per month (Physical pieces: single items + combo child items)
        $salesQtyAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos.sale_date, '%Y-%m') as ym_code, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity
                    WHEN (products.type != 'combo' OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity
                    ELSE 0
                END
            ), 0) as month_qty")
            ->groupBy(DB::raw("DATE_FORMAT(pos.sale_date, '%Y-%m')"))
            ->pluck('month_qty', 'ym_code');

        // 2b. POS Exchange New Qty per month
        $exchangeQtyAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m') as ym_code, COALESCE(SUM(pos_exchange_items.quantity), 0) as month_qty")
            ->groupBy(DB::raw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m')"))
            ->pluck('month_qty', 'ym_code');

        // 3. Gross POS COGS per month (Physical items cost)
        $cogsAggregates = DB::table('pos_items')
            ->join('pos', 'pos_items.pos_sale_id', '=', 'pos.id')
            ->leftJoin('products', 'pos_items.product_id', '=', 'products.id')
            ->where('pos.sale_date', '>=', $startDate)
            ->where('pos.sale_date', '<=', $endDate)
            ->where('pos.status', '!=', 'cancelled')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos.sale_date, '%Y-%m') as ym_code, COALESCE(SUM(
                CASE 
                    WHEN pos_items.parent_item_id IS NOT NULL THEN pos_items.quantity * COALESCE(products.cost, 0)
                    WHEN (products.type != 'combo' OR products.type IS NULL) AND pos_items.parent_item_id IS NULL THEN pos_items.quantity * COALESCE(products.cost, 0)
                    ELSE 0
                END
            ), 0) as total_cogs")
            ->groupBy(DB::raw("DATE_FORMAT(pos.sale_date, '%Y-%m')"))
            ->pluck('total_cogs', 'ym_code');

        // 3b. Exchange New COGS per month
        $exchangeCogsAggregates = DB::table('pos_exchange_items')
            ->join('pos_exchanges', 'pos_exchange_items.pos_exchange_id', '=', 'pos_exchanges.id')
            ->join('products', 'pos_exchange_items.product_id', '=', 'products.id')
            ->where('pos_exchanges.exchange_date', '>=', $startDate)
            ->where('pos_exchanges.exchange_date', '<=', $endDate)
            ->where('pos_exchanges.status', 'completed')
            ->where('pos_exchange_items.type', 'new')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where('pos_exchanges.branch_id', (int)$selectedBranchId);
            })
            ->selectRaw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m') as ym_code, COALESCE(SUM(pos_exchange_items.quantity * COALESCE(products.cost, 0)), 0) as total_cogs")
            ->groupBy(DB::raw("DATE_FORMAT(pos_exchanges.exchange_date, '%Y-%m')"))
            ->pluck('total_cogs', 'ym_code');

        // 4. Monthly Sale Returns Qty
        $monthlyReturnAggregates = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("DATE_FORMAT(sale_returns.return_date, '%Y-%m') as ym_code, COALESCE(SUM(sale_return_items.returned_qty), 0) as ret_qty")
            ->groupBy(DB::raw("DATE_FORMAT(sale_returns.return_date, '%Y-%m')"))
            ->get()
            ->keyBy('ym_code');

        // 5. Monthly Returned COGS
        $monthlyReturnCogsAggregates = DB::table('sale_returns')
            ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
            ->join('products', 'sale_return_items.product_id', '=', 'products.id')
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_returns.return_date', '<=', $endDate)
            ->where('sale_returns.status', '!=', 'rejected')
            ->when($selectedBranchId !== 'all' && is_numeric($selectedBranchId), function ($q) use ($selectedBranchId) {
                return $q->where(function($sq) use ($selectedBranchId) {
                    $sq->where(function($bSq) use ($selectedBranchId) {
                        $bSq->where('sale_returns.return_to_type', 'branch')
                            ->where('sale_returns.return_to_id', (int)$selectedBranchId);
                    })->orWhere(function($pSq) use ($selectedBranchId) {
                        $pSq->whereNull('sale_returns.return_to_type')
                            ->where('pos.branch_id', (int)$selectedBranchId);
                    })->orWhere('sale_returns.return_to_id', (int)$selectedBranchId);
                });
            })
            ->selectRaw("DATE_FORMAT(sale_returns.return_date, '%Y-%m') as ym_code, COALESCE(SUM(sale_return_items.returned_qty * COALESCE(products.cost, 0)), 0) as return_cogs")
            ->groupBy(DB::raw("DATE_FORMAT(sale_returns.return_date, '%Y-%m')"))
            ->pluck('return_cogs', 'ym_code');

        // 6. Monthly Operating Expenses from Journal Entries
        $expenseQuery = DB::table('journal_entries')
            ->join('journals', 'journal_entries.journal_id', '=', 'journals.id')
            ->join('chart_of_accounts', 'journal_entries.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->join('chart_of_account_types', 'chart_of_accounts.type_id', '=', 'chart_of_account_types.id')
            ->where('chart_of_account_types.name', 'like', 'Expense%')
            ->where('chart_of_accounts.name', 'not like', '%Purchase%')
            ->where('journals.entry_date', '>=', $startDate)
            ->where('journals.entry_date', '<=', $endDate);

        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $expenseQuery->where('journals.branch_id', (int)$selectedBranchId);
        }

        $expenseAggregates = $expenseQuery
            ->selectRaw("DATE_FORMAT(journals.entry_date, '%Y-%m') as ym_code, COALESCE(SUM(journal_entries.debit) - SUM(journal_entries.credit), 0) as total_expense")
            ->groupBy(DB::raw("DATE_FORMAT(journals.entry_date, '%Y-%m')"))
            ->pluck('total_expense', 'ym_code');

        // 6b. Monthly Un-journaled Employee Salary Payments (matches ReportController exactly)
        $salaryQuery = DB::table('salary_payments')
            ->where('payment_date', '>=', $startDate)
            ->where('payment_date', '<=', $endDate)
            ->whereNotExists(function($q) {
                $q->select(DB::raw(1))
                  ->from('journals')
                  ->whereRaw('journals.voucher_no = CONCAT("SAL-", DATE_FORMAT(salary_payments.payment_date, "%Y%m%d"), "-", LPAD(salary_payments.id, 4, "0"))');
            });

        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $salaryQuery->where('branch_id', (int)$selectedBranchId);
        }

        $salaryAggregates = $salaryQuery
            ->selectRaw("DATE_FORMAT(payment_date, '%Y-%m') as ym_code, COALESCE(SUM(paid_amount + COALESCE(bonus_amount, 0) + COALESCE(festival_bonus_amount, 0)), 0) as total_salary")
            ->groupBy(DB::raw("DATE_FORMAT(payment_date, '%Y-%m')"))
            ->pluck('total_salary', 'ym_code');

        // 6c. Monthly Other Incomes / Credit Vouchers (matches ReportController exactly)
        $creditVoucherQuery = DB::table('journal_entries')
            ->join('journals', 'journal_entries.journal_id', '=', 'journals.id')
            ->join('chart_of_accounts', 'journal_entries.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->join('chart_of_account_types', 'chart_of_accounts.type_id', '=', 'chart_of_account_types.id')
            ->where('chart_of_account_types.name', 'like', 'Revenue%')
            ->where('chart_of_accounts.name', 'not like', '%Sales%')
            ->where('chart_of_accounts.name', 'not like', '%Sale%')
            ->where('chart_of_accounts.name', 'not like', '%Purchase%')
            ->where('journals.entry_date', '>=', $startDate)
            ->where('journals.entry_date', '<=', $endDate);

        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $creditVoucherQuery->where('journals.branch_id', (int)$selectedBranchId);
        }

        $otherIncomeAggregates = $creditVoucherQuery
            ->selectRaw("DATE_FORMAT(journals.entry_date, '%Y-%m') as ym_code, COALESCE(SUM(journal_entries.credit) - SUM(journal_entries.debit), 0) as total_income")
            ->groupBy(DB::raw("DATE_FORMAT(journals.entry_date, '%Y-%m')"))
            ->pluck('total_income', 'ym_code');

        $salesQtys = [];
        $salesAmounts = [];
        $cogsAmounts = [];
        $grossProfits = [];
        $grossProfitPcts = [];
        $operatingExpenses = [];
        $otherIncomes = [];
        $netProfits = [];
        $netProfitPcts = [];
        $netMarkupPcts = [];

        foreach ($months as $mMeta) {
            $ymKey = $mMeta['ym_code'];
            $mStart = $mMeta['start'];
            $mEnd = $mMeta['end'];

            // Quantities
            $grossQty = (float) ($salesQtyAggregates->get($ymKey) ?? 0);
            $exchQty = (float) ($exchangeQtyAggregates->get($ymKey) ?? 0);
            $retAgg = $monthlyReturnAggregates->get($ymKey);
            $retQty = (float) ($retAgg->ret_qty ?? 0);
            $netQty = max(0, ($grossQty + $exchQty) - $retQty);

            // Month-specific Cash Profit Data (evaluated for this month's window, 100% matches Cash Profit Report)
            $mCpData = $this->calculateCashProfitData($mStart, $mEnd, $selectedBranchId);
            $cashAmt = (float) ($mCpData['total_product_collected'] ?? 0);
            $gp = (float) ($mCpData['total_cash_profit'] ?? 0);
            $netCogs = (float) ($mCpData['total_estimated_cost'] ?? 0);
            $gpPct = $cashAmt > 0 ? round(($gp / $cashAmt) * 100, 2) : 0;

            // Operating expenses for this month (Journals + Un-journaled Salaries)
            $jExp = (float) ($expenseAggregates->get($ymKey) ?? 0);
            $sExp = (float) ($salaryAggregates->get($ymKey) ?? 0);
            $exp = max(0, $jExp + $sExp);

            // Other income (Credit vouchers for this month)
            $otherInc = max(0, (float) ($otherIncomeAggregates->get($ymKey) ?? 0));

            // Net Profit
            $np = ($gp + $otherInc) - $exp;
            $npPct = $cashAmt > 0 ? round(($np / $cashAmt) * 100, 2) : 0;
            $npMarkupPct = $netCogs > 0 ? round(($np / $netCogs) * 100, 2) : 0;

            $salesQtys[] = $netQty;
            $salesAmounts[] = $cashAmt;
            $cogsAmounts[] = $netCogs;
            $grossProfits[] = $gp;
            $grossProfitPcts[] = $gpPct;
            $operatingExpenses[] = $exp;
            $otherIncomes[] = $otherInc;
            $netProfits[] = $np;
            $netProfitPcts[] = $npPct;
            $netMarkupPcts[] = $npMarkupPct;
        }

        $totalQty = array_sum($salesQtys);
        $totalSalesAmt = array_sum($salesAmounts);
        $totalCogsAmt = array_sum($cogsAmounts);
        $totalGrossProfit = array_sum($grossProfits);
        $totalGrossProfitPct = $totalSalesAmt > 0 ? round(($totalGrossProfit / $totalSalesAmt) * 100, 2) : 0;
        $totalExpense = array_sum($operatingExpenses);
        $totalOtherIncome = array_sum($otherIncomes);
        $totalNetProfit = ($totalGrossProfit + $totalOtherIncome) - $totalExpense;
        $totalNetProfitPct = $totalSalesAmt > 0 ? round(($totalNetProfit / $totalSalesAmt) * 100, 2) : 0;
        $totalNetMarkupPct = $totalCogsAmt > 0 ? round(($totalNetProfit / $totalCogsAmt) * 100, 2) : 0;

        $rows = [
            'month_sales_qty' => [
                'label' => 'Month Sales Qty',
                'values' => $salesQtys,
                'year_total' => $totalQty,
                'format' => 'qty'
            ],
            'month_sales_amount' => [
                'label' => 'Month Sales Amount',
                'values' => $salesAmounts,
                'year_total' => $totalSalesAmt,
                'format' => 'currency'
            ],
            'cogs' => [
                'label' => 'Cost of Goods Sold (COGS)',
                'values' => $cogsAmounts,
                'year_total' => $totalCogsAmt,
                'format' => 'currency'
            ],
            'gross_profit' => [
                'label' => 'Gross Cash Profit',
                'values' => $grossProfits,
                'year_total' => $totalGrossProfit,
                'format' => 'currency_highlight'
            ],
            'operating_expenses' => [
                'label' => 'Operating Expenses',
                'values' => $operatingExpenses,
                'year_total' => $totalExpense,
                'format' => 'currency_expense'
            ],
        ];

        if ($totalOtherIncome > 0) {
            $rows['other_income'] = [
                'label' => 'Other Incomes (Credit Vouchers)',
                'values' => $otherIncomes,
                'year_total' => $totalOtherIncome,
                'format' => 'currency'
            ];
        }

        $rows['net_profit'] = [
            'label' => 'Net Profit',
            'values' => $netProfits,
            'year_total' => $totalNetProfit,
            'format' => 'currency_net'
        ];
        $rows['net_profit_pct'] = [
            'label' => 'Net Profit % (Margin)',
            'values' => $netProfitPcts,
            'year_total' => $totalNetProfitPct,
            'format' => 'percent'
        ];
        $rows['net_markup_pct'] = [
            'label' => 'Net Markup % (On Cost)',
            'values' => $netMarkupPcts,
            'year_total' => $totalNetMarkupPct,
            'format' => 'percent'
        ];

        return [
            'months' => $monthHeadings,
            'rows' => $rows
        ];
    }

    /**
     * Section 6: Expense Statement — Branch Wise (Dynamic Month Columns)
     */
    private function getExpenseStatement($branches, $selectedBranchId, $months)
    {
        $monthHeadings = array_column($months, 'label');
        $activeBranches = $branches;
        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $activeBranches = $branches->where('id', (int)$selectedBranchId);
        }

        $startDate = $months[0]['start'];
        $endDate = $months[count($months) - 1]['end'];

        $expenseJournalQuery = DB::table('journal_entries')
            ->join('journals', 'journal_entries.journal_id', '=', 'journals.id')
            ->join('chart_of_accounts', 'journal_entries.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->join('chart_of_account_types', 'chart_of_accounts.type_id', '=', 'chart_of_account_types.id')
            ->where('chart_of_account_types.name', 'like', 'Expense%')
            ->where('chart_of_accounts.name', 'not like', '%Purchase%')
            ->where('journals.entry_date', '>=', $startDate)
            ->where('journals.entry_date', '<=', $endDate);

        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $expenseJournalQuery->where('journals.branch_id', (int)$selectedBranchId);
        }

        $expenseData = $expenseJournalQuery
            ->selectRaw("journals.branch_id, DATE_FORMAT(journals.entry_date, '%Y-%m') as ym_code, COALESCE(SUM(journal_entries.debit) - SUM(journal_entries.credit), 0) as amount")
            ->groupBy('journals.branch_id', DB::raw("DATE_FORMAT(journals.entry_date, '%Y-%m')"))
            ->get()
            ->groupBy(function($item) {
                return (string)($item->branch_id ?? 'head_office');
            });

        // Un-journaled Employee Salary Payments by branch
        $salaryJournalQuery = DB::table('salary_payments')
            ->where('payment_date', '>=', $startDate)
            ->where('payment_date', '<=', $endDate)
            ->whereNotExists(function($q) {
                $q->select(DB::raw(1))
                  ->from('journals')
                  ->whereRaw('journals.voucher_no = CONCAT("SAL-", DATE_FORMAT(salary_payments.payment_date, "%Y%m%d"), "-", LPAD(salary_payments.id, 4, "0"))');
            });

        if ($selectedBranchId !== 'all' && is_numeric($selectedBranchId)) {
            $salaryJournalQuery->where('branch_id', (int)$selectedBranchId);
        }

        $salaryData = $salaryJournalQuery
            ->selectRaw("COALESCE(branch_id, 0) as branch_id, DATE_FORMAT(payment_date, '%Y-%m') as ym_code, COALESCE(SUM(paid_amount + COALESCE(bonus_amount, 0) + COALESCE(festival_bonus_amount, 0)), 0) as amount")
            ->groupBy(DB::raw("COALESCE(branch_id, 0)"), DB::raw("DATE_FORMAT(payment_date, '%Y-%m')"))
            ->get()
            ->groupBy(function($item) {
                return (string)($item->branch_id ?: 'head_office');
            });

        $branchRows = [];
        $monthlyTotals = array_fill(0, count($months), 0);
        $totalYearExpense = 0;

        foreach ($activeBranches as $b) {
            $branchMonthlyData = $expenseData->get((string)$b->id) ?? collect();
            $mappedByMonth = $branchMonthlyData->keyBy('ym_code');

            $branchSalaryData = $salaryData->get((string)$b->id) ?? collect();
            $mappedSalaryByMonth = $branchSalaryData->keyBy('ym_code');

            $monthlyVals = [];
            $yearTotal = 0;

            foreach ($months as $mIdx => $mMeta) {
                $ymKey = $mMeta['ym_code'];
                $jVal = (float) ($mappedByMonth->has($ymKey) ? max(0, $mappedByMonth->get($ymKey)->amount) : 0);
                $sVal = (float) ($mappedSalaryByMonth->has($ymKey) ? max(0, $mappedSalaryByMonth->get($ymKey)->amount) : 0);
                $val = $jVal + $sVal;

                $monthlyVals[] = $val;
                $yearTotal += $val;
                $monthlyTotals[$mIdx] += $val;
            }

            $totalYearExpense += $yearTotal;

            $branchRows[] = [
                'branch' => $b->name,
                'months' => $monthlyVals,
                'year_total' => $yearTotal
            ];
        }

        // Also check if there are expenses with null branch_id (Head Office/General) when viewing all branches
        if (($selectedBranchId === 'all' || $selectedBranchId === 'null') && ($expenseData->has('head_office') || $salaryData->has('head_office'))) {
            $hoMonthlyData = $expenseData->get('head_office') ?? collect();
            $mappedByMonth = $hoMonthlyData->keyBy('ym_code');

            $hoSalaryData = $salaryData->get('head_office') ?? collect();
            $mappedSalaryByMonth = $hoSalaryData->keyBy('ym_code');

            $monthlyVals = [];
            $yearTotal = 0;

            foreach ($months as $mIdx => $mMeta) {
                $ymKey = $mMeta['ym_code'];
                $jVal = (float) ($mappedByMonth->has($ymKey) ? max(0, $mappedByMonth->get($ymKey)->amount) : 0);
                $sVal = (float) ($mappedSalaryByMonth->has($ymKey) ? max(0, $mappedSalaryByMonth->get($ymKey)->amount) : 0);
                $val = $jVal + $sVal;

                $monthlyVals[] = $val;
                $yearTotal += $val;
                $monthlyTotals[$mIdx] += $val;
            }

            if ($yearTotal > 0) {
                $totalYearExpense += $yearTotal;
                $branchRows[] = [
                    'branch' => 'Head Office / General',
                    'months' => $monthlyVals,
                    'year_total' => $yearTotal
                ];
            }
        }

        return [
            'months' => $monthHeadings,
            'branches' => $branchRows,
            'total' => [
                'months' => $monthlyTotals,
                'year_total' => $totalYearExpense
            ]
        ];
    }

    /**
     * Calculate Cash-Basis Profit & Loss data (delegated to CashProfitService)
     */
    private function calculateCashProfitData($startDate, $endDate, $selectedBranchId = 'all'): array
    {
        return app(\App\Services\CashProfitService::class)->calculateCashProfitData($startDate, $endDate, $selectedBranchId);
    }

    /**
     * Read-Only Browser Diagnostic: Compare Sell List vs Dashboard Totals
     * Route: /erp/debug-sales-discrepancy
     */
    public function debugSalesDiscrepancy(Request $request)
    {
        $this->checkSuperAdminAccess();

        $branchArg = $request->get('branch_id', 'all');
        $startDate = $request->filled('start_date')
            ? Carbon::parse($request->start_date)->startOfDay()
            : Carbon::now()->startOfMonth()->startOfDay();
        $endDate = $request->filled('end_date')
            ? Carbon::parse($request->end_date)->endOfDay()
            : Carbon::now()->endOfDay();

        $startStr = $startDate->format('Y-m-d H:i:s');
        $endStr = $endDate->format('Y-m-d H:i:s');

        $allBranches = Branch::where('status', 'active')->select('id', 'name')->orderBy('id')->get();
        $branches = ($branchArg !== 'all' && is_numeric($branchArg))
            ? $allBranches->where('id', (int) $branchArg)
            : $allBranches;

        $lines = [];
        $lines[] = "=================================================================";
        $lines[] = " SALES DISCREPANCY DIAGNOSTIC (READ-ONLY)";
        $lines[] = " Period: {$startStr}  to  {$endStr}";
        $lines[] = "=================================================================";
        $lines[] = "";

        foreach ($branches as $branch) {
            $bId = (int) $branch->id;
            $lines[] = "-----------------------------------------------------------------";
            $lines[] = "Branch #{$bId}: {$branch->name}";
            $lines[] = "-----------------------------------------------------------------";

            // A. SELL LIST (PosController@index + table.blade.php:518)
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
                ->selectRaw('COALESCE(SUM(pos.vat_amount), 0) as total_vat, COALESCE(SUM(pos.exchange_amount), 0) as total_exchange')
                ->first();

            $sellListReturnTotals = empty($filteredItemIds) && empty($filteredPosIds) ? null : DB::table('sale_return_items')
                ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
                ->where('sale_returns.status', '!=', 'rejected')
                ->where(function ($q) use ($filteredItemIds, $filteredPosIds) {
                    if (!empty($filteredItemIds)) {
                        $q->whereIn('sale_return_items.sale_item_id', $filteredItemIds);
                    }
                    if (!empty($filteredPosIds)) {
                        $q->orWhereIn('sale_returns.pos_sale_id', $filteredPosIds);
                    }
                })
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

            // B. DASHBOARD / SUPER ADMIN DASHBOARD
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

            $lines[] = sprintf("  Sell List Gross Items      : %12.2f", $sellListPosItemsAmt);
            $lines[] = sprintf("  Sell List Returns (Reg+Ex) : %12.2f (Reg: %.2f, Exch: %.2f)", $slRegRet + $slExchRet, $slRegRet, $slExchRet);
            $lines[] = sprintf("  Sell List Exchange Net     : %12.2f (Exch: %.2f - Disc: %.2f [Global: %.2f, Item: %.2f])", $slExch - $slExchDisc, $slExch, $slExchDisc, $sellListExchGlobalDisc, $sellListExchItemDisc);
            $lines[] = sprintf("  Sell List Net VAT          : %12.2f", $slVat);
            $lines[] = sprintf("  Sell List Total (Excl VAT) : %12.2f", $sellListNetExclVat);
            $lines[] = sprintf("  Sell List Total (Incl VAT) : %12.2f", $sellListNetInclVat);
            $lines[] = "  ---";
            $lines[] = sprintf("  Dashboard Gross Items      : %12.2f", $dashPosItemsAmt);
            $lines[] = sprintf("  Dashboard Exchange Net     : %12.2f (Items: %.2f - Disc: %.2f)", $dashExchNet, $dashExchAmtRaw, $dashExchDisc);
            $lines[] = sprintf("  Dashboard Returns          : %12.2f", $dashRetAmt);
            $lines[] = sprintf("  Dashboard Total            : %12.2f", $dashNet);
            $lines[] = "  ---";
            $lines[] = sprintf("  DIFF (SellList Excl VAT - Dash): %+10.2f", $diffExclVat);
            $lines[] = sprintf("  DIFF (SellList Incl VAT - Dash): %+10.2f", $diffInclVat);
            $lines[] = "";

            // C. ROOT-CAUSE BREAKDOWN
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
                $lines[] = "  [1] Cancelled POS Sales (included in Sell List, excluded in Dashboard):";
                foreach ($cancelledPos as $row) {
                    $lines[] = "      - POS #{$row->id} ({$row->sale_number}) | Date: {$row->sale_date} | Amt: {$row->amt}";
                }
            }

            $noInvoicePos = DB::table('pos')
                ->leftJoin('invoices', 'pos.invoice_id', '=', 'invoices.id')
                ->where('pos.branch_id', $bId)
                ->whereBetween('pos.sale_date', [$startStr, $endStr])
                ->whereNull('invoices.id')
                ->select('pos.id', 'pos.sale_number', 'pos.exchange_amount', 'pos.vat_amount')
                ->get();
            if ($noInvoicePos->isNotEmpty()) {
                $lines[] = "  [2] POS Sales missing Invoice (dropped from Sell List exchange/VAT):";
                foreach ($noInvoicePos as $row) {
                    $lines[] = "      - POS #{$row->id} ({$row->sale_number}) | ExchAmt: {$row->exchange_amount} | VAT: {$row->vat_amount}";
                }
            }

            if (!empty($filteredItemIds)) {
                $rejectedReturns = DB::table('sale_return_items')
                    ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
                    ->whereIn('sale_return_items.sale_item_id', $filteredItemIds)
                    ->where('sale_returns.status', 'rejected')
                    ->select('sale_returns.id', 'sale_returns.return_date', 'sale_returns.refund_type', DB::raw('SUM(sale_return_items.total_price) as amt'))
                    ->groupBy('sale_returns.id', 'sale_returns.return_date', 'sale_returns.refund_type')
                    ->get();
                if ($rejectedReturns->isNotEmpty()) {
                    $lines[] = "  [3] Rejected Sale Returns (subtracted in Sell List, ignored in Dashboard):";
                    foreach ($rejectedReturns as $row) {
                        $lines[] = "      - Return #{$row->id} ({$row->refund_type}) | Date: {$row->return_date} | Amt: {$row->amt}";
                    }
                }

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
                    $lines[] = "  [4a] Cross-Date Returns (Sale in period, Return OUTSIDE period -> subtracted only in Sell List):";
                    foreach ($crossDateRetOut as $row) {
                        $lines[] = "      - Return #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ReturnDate: {$row->return_date} | Amt: {$row->amt}";
                    }
                }
            }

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
                $lines[] = "  [4b] Cross-Date Returns (Return in period, Sale OUTSIDE period -> subtracted only in Dashboard):";
                foreach ($crossDateRetIn as $row) {
                    $lines[] = "      - Return #{$row->id} | Sale: " . ($row->sale_number ?? 'N/A') . " (" . ($row->sale_date ?? 'N/A') . ") | ReturnDate: {$row->return_date} | Amt: {$row->amt}";
                }
            }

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
                $lines[] = "  [5] Cross-Branch / Warehouse Returns (Sell List uses pos.branch_id, Dashboard uses return_to_id):";
                foreach ($crossBranchRet as $row) {
                    $lines[] = "      - Return #{$row->id} | Sale: {$row->sale_number} | POS Branch: {$row->pos_branch} | ReturnTo: {$row->return_to_type}#{$row->return_to_id} | Amt: {$row->amt}";
                }
            }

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
                    $lines[] = "  [6a] Cross-Date Exchanges (Sale in period, Exchange OUTSIDE period -> added only in Sell List):";
                    foreach ($crossDateExchOut as $row) {
                        $lines[] = "      - Exchange #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ExchDate: {$row->exchange_date} | NewAmt: {$row->total_new_amount} | Disc: {$row->discount_amount}";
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
                $lines[] = "  [6b] Cross-Date Exchanges (Exchange in period, Sale OUTSIDE period -> added only in Dashboard):";
                foreach ($crossDateExchIn as $row) {
                    $lines[] = "      - Exchange #{$row->id} | Sale: {$row->sale_number} ({$row->sale_date}) | ExchDate: {$row->exchange_date} | NewAmt: {$row->total_new_amount} | Disc: {$row->discount_amount}";
                }
            }

            if ($sellListExchItemDisc > 0) {
                $lines[] = sprintf("  [7] Double-Subtracted Exchange Item Discount in Sell List: %.2f", $sellListExchItemDisc);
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
                    $lines[] = "  [8] pos.exchange_amount != SUM(pos_exchanges.total_new_amount):";
                    foreach ($exchMismatch as $row) {
                        $lines[] = "      - POS #{$row->id} ({$row->sale_number}) | pos.exchange_amount: {$row->exchange_amount} | pos_exchanges sum: {$row->sum_exch_new}";
                    }
                }
            }

            // [9] Dashboard Return Items NOT matched in Sell List ($filteredItemIds)
            $unmatchedDashReturns = DB::table('sale_returns')
                ->join('sale_return_items', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                ->leftJoin('pos', 'sale_returns.pos_sale_id', '=', 'pos.id')
                ->leftJoin('pos_items', 'sale_return_items.sale_item_id', '=', 'pos_items.id')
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
                ->when(!empty($filteredItemIds), function ($q) use ($filteredItemIds) {
                    return $q->where(function ($sub) use ($filteredItemIds) {
                        $sub->whereNull('sale_return_items.sale_item_id')
                            ->orWhereNotIn('sale_return_items.sale_item_id', $filteredItemIds);
                    });
                })
                ->select(
                    'sale_returns.id as return_id',
                    'sale_returns.pos_sale_id',
                    'sale_returns.return_date',
                    'sale_returns.refund_type',
                    'sale_returns.status',
                    'sale_returns.return_to_type',
                    'sale_returns.return_to_id',
                    'sale_return_items.id as return_item_id',
                    'sale_return_items.sale_item_id',
                    'sale_return_items.returned_qty',
                    'sale_return_items.total_price',
                    'pos.sale_number',
                    'pos.branch_id as pos_branch_id',
                    'pos.sale_date',
                    'pos_items.parent_item_id'
                )
                ->get();

            if ($unmatchedDashReturns->isNotEmpty()) {
                $lines[] = "  [9] Dashboard Return Items NOT matched in Sell List:";
                foreach ($unmatchedDashReturns as $row) {
                    $lines[] = "      - Return #{$row->return_id} (Item #{$row->return_item_id}) | Amt: {$row->total_price} | Qty: {$row->returned_qty} | Type: {$row->refund_type} | Status: {$row->status}";
                    $lines[] = "        ReturnDate: {$row->return_date} | ReturnTo: " . ($row->return_to_type ?? 'null') . "#" . ($row->return_to_id ?? 'null');
                    $lines[] = "        pos_sale_id: " . ($row->pos_sale_id ?? 'NULL') . " (" . ($row->sale_number ?? 'N/A') . ", Branch: " . ($row->pos_branch_id ?? 'N/A') . ", SaleDate: " . ($row->sale_date ?? 'N/A') . ")";
                    $lines[] = "        sale_item_id: " . ($row->sale_item_id ?? 'NULL') . " | pos_items.parent_item_id: " . ($row->parent_item_id ?? 'NULL');
                }
            }

            $lines[] = "";
        }

        $branchOptions = '<option value="all"' . ($branchArg === 'all' ? ' selected' : '') . '>All Active Branches</option>';
        foreach ($allBranches as $b) {
            $sel = ((string) $branchArg === (string) $b->id) ? ' selected' : '';
            $branchOptions .= '<option value="' . e($b->id) . '"' . $sel . '>' . e($b->name) . ' (#' . e($b->id) . ')</option>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Sales Discrepancy Diagnostic</title>'
            . '<style>body{font-family:monospace;background:#111;color:#eee;padding:20px;}'
            . 'form{background:#1e1e1e;padding:12px 16px;border-radius:6px;margin-bottom:16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;}'
            . 'select,input,button{padding:6px 10px;border-radius:4px;border:1px solid #444;background:#222;color:#fff;}'
            . 'button{background:#0d6efd;border-color:#0d6efd;cursor:pointer;font-weight:bold;}'
            . 'pre{background:#1a1a1a;padding:16px;border-radius:6px;overflow-x:auto;line-height:1.45;}</style></head><body>'
            . '<form method="GET">'
            . '<label>Branch: <select name="branch_id">' . $branchOptions . '</select></label>'
            . '<label>Start: <input type="date" name="start_date" value="' . e($startDate->format('Y-m-d')) . '"></label>'
            . '<label>End: <input type="date" name="end_date" value="' . e($endDate->format('Y-m-d')) . '"></label>'
            . '<button type="submit">Run Check</button>'
            . '</form>'
            . '<pre>' . e(implode("\n", $lines)) . '</pre>'
            . '</body></html>';

        return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8');
    }
}

