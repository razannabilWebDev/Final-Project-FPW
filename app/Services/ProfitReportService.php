<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProfitReportService
{
    /**
     * Ringkasan keuntungan untuk satu periode.
     *
     * @return array<string, mixed>
     */
    public function summarize(?Carbon $start, ?Carbon $end): array
    {
        $salesQuery = Sale::query()->where('status', 'completed');
        $expensesQuery = Expense::query();

        if ($start !== null && $end !== null) {
            $salesQuery->whereBetween('completed_at', [$start, $end]);
            $expensesQuery
                ->whereDate('expense_date', '>=', $start->toDateString())
                ->whereDate('expense_date', '<=', $end->toDateString());
        }

        $sales = $salesQuery->with('items')->get();

        $menuSales = $sales->where('type', 'menu');
        $manualSales = $sales->where('type', 'manual');

        $menuRevenue = (float) $menuSales->sum('total');
        $manualRevenue = (float) $manualSales->sum('total');
        $revenue = $menuRevenue + $manualRevenue;

        $hpp = 0.0;
        foreach ($menuSales as $sale) {
            foreach ($sale->items as $item) {
                $hpp += (float) $item->hpp_snapshot * (float) $item->quantity;
            }
        }

        $expenses = (float) (clone $expensesQuery)->sum('amount');
        $grossProfit = $revenue - $hpp;
        $netProfit = $grossProfit - $expenses;

        return [
            'start' => $start,
            'end' => $end,
            'revenue' => $revenue,
            'menuRevenue' => $menuRevenue,
            'manualRevenue' => $manualRevenue,
            'hpp' => $hpp,
            'hppAvailable' => $menuSales->isNotEmpty(),
            'expenses' => $expenses,
            'grossProfit' => $grossProfit,
            'netProfit' => $netProfit,
            'transactionCount' => $sales->count(),
            'menuCount' => $menuSales->count(),
            'manualCount' => $manualSales->count(),
        ];
    }

    /**
     * Apakah ada penjualan selesai atau biaya pada rentang tertentu?
     */
    public function hasData(Carbon $start, Carbon $end): bool
    {
        $hasSale = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$start, $end])
            ->exists();

        if ($hasSale) {
            return true;
        }

        return Expense::query()
            ->whereDate('expense_date', '>=', $start->toDateString())
            ->whereDate('expense_date', '<=', $end->toDateString())
            ->exists();
    }

    /**
     * Ringkasan per hari untuk grafik tren.
     *
     * Tanpa filter tanggal, grafik memakai rentang data yang benar-benar ada
     * (bukan "30 hari terakhir" yang bisa kosong saat data dummy dibuat
     * pada bulan sebelumnya).
     *
     * @return Collection<int, object>
     */
    public function dailyTrend(?Carbon $start, ?Carbon $end): Collection
    {
        if ($start === null || $end === null) {
            [$dataStart, $dataEnd] = $this->dataRange();

            $start ??= $dataStart ?? now()->subDays(29)->startOfDay();
            $end ??= $dataEnd ?? now()->endOfDay();
        }

        $sales = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$start, $end])
            ->with('items')
            ->get();

        $expenses = Expense::query()
            ->whereDate('expense_date', '>=', $start->toDateString())
            ->whereDate('expense_date', '<=', $end->toDateString())
            ->get(['expense_date', 'amount']);

        $rows = [];

        foreach ($sales as $sale) {
            $day = $sale->completed_at?->toDateString();
            if ($day === null) {
                continue;
            }

            $row = $rows[$day] ??= [
                'day' => $day,
                'menu_revenue' => 0.0,
                'manual_revenue' => 0.0,
                'hpp' => 0.0,
                'expenses' => 0.0,
                'transactions' => 0,
            ];

            $row['transactions']++;
            if ($sale->type === 'manual') {
                $row['manual_revenue'] += (float) $sale->total;
            } else {
                $row['menu_revenue'] += (float) $sale->total;
                foreach ($sale->items as $item) {
                    $row['hpp'] += (float) $item->hpp_snapshot * (float) $item->quantity;
                }
            }
            $rows[$day] = $row;
        }

        foreach ($expenses as $expense) {
            $day = $expense->expense_date?->toDateString();
            if ($day === null) {
                continue;
            }
            $row = $rows[$day] ??= [
                'day' => $day,
                'menu_revenue' => 0.0,
                'manual_revenue' => 0.0,
                'hpp' => 0.0,
                'expenses' => 0.0,
                'transactions' => 0,
            ];
            $row['expenses'] += (float) $expense->amount;
            $rows[$day] = $row;
        }

        ksort($rows);

        return collect($rows)->map(static function (array $row): object {
            $row['net_profit'] = $row['menu_revenue'] + $row['manual_revenue'] - $row['hpp'] - $row['expenses'];

            return (object) $row;
        })->values();
    }

    /**
     * Rentang tanggal data yang benar-benar tersedia (penjualan selesai +
     * biaya operasional). Dipakai sebagai fallback saat filter kosong agar
     * grafik tetap menampilkan data historis.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    public function dataRange(): array
    {
        $saleStart = Sale::query()->where('status', 'completed')->min('completed_at');
        $saleEnd = Sale::query()->where('status', 'completed')->max('completed_at');
        $expenseStart = Expense::query()->min('expense_date');
        $expenseEnd = Expense::query()->max('expense_date');

        $starts = array_filter([$saleStart, $expenseStart]);
        $ends = array_filter([$saleEnd, $expenseEnd]);

        if ($starts === [] || $ends === []) {
            return [null, null];
        }

        $min = min($starts);
        $max = max($ends);

        return [
            Carbon::parse($min)->startOfDay(),
            Carbon::parse($max)->endOfDay(),
        ];
    }

    /**
     * Menu terlaris pada periode (hanya penjualan berbasis menu).
     *
     * @return Collection<int, object>
     */
    public function topMenus(?Carbon $start, ?Carbon $end, int $limit = 5): Collection
    {
        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.status', 'completed')
            ->where('sales.type', 'menu')
            ->select(
                'sale_items.menu_name_snapshot as name',
                DB::raw('SUM(sale_items.quantity) as qty'),
                DB::raw('SUM(sale_items.subtotal) as revenue'),
            )
            ->groupBy('sale_items.menu_name_snapshot')
            ->orderByDesc('qty')
            ->limit($limit);

        if ($start !== null && $end !== null) {
            $query->whereBetween('sales.completed_at', [$start, $end]);
        }

        return $query->get();
    }

    /**
     * Rincian transaksi & biaya untuk tabel laporan.
     *
     * @return array{sales: LengthAwarePaginator, expenses: LengthAwarePaginator}
     */
    public function details(?Carbon $start, ?Carbon $end): array
    {
        $salesQuery = Sale::query()->where('status', 'completed')->with('items')->latest('completed_at');
        $expensesQuery = Expense::query()->with('category')->latest('expense_date');

        if ($start !== null && $end !== null) {
            $salesQuery->whereBetween('completed_at', [$start, $end]);
            $expensesQuery
                ->whereDate('expense_date', '>=', $start->toDateString())
                ->whereDate('expense_date', '<=', $end->toDateString());
        }

        return [
            'sales' => $salesQuery->paginate(10, ['*'], 'sales_page')->withQueryString(),
            'expenses' => $expensesQuery->paginate(10, ['*'], 'expenses_page')->withQueryString(),
        ];
    }
}
