<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\ProfitReportService;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfitReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $category = ExpenseCategory::create(['name' => 'Listrik/Air', 'is_active' => true]);
        Expense::create([
            'expense_category_id' => $category->id,
            'expense_date' => now()->toDateString(),
            'amount' => 50000,
            'created_by' => null,
        ]);
    }

    private function actingUser(UserRole $role = UserRole::Admin): User
    {
        $user = User::factory()->state(['role' => $role])->create();
        $this->actingAs($user);

        return $user;
    }

    private function completedMenuSale(float $total, float $hppPerPortion, float $qty = 1): Sale
    {
        $sale = Sale::create([
            'transaction_code' => 'TRX-TEST-'.fake()->unique()->numerify('####'),
            'type' => 'menu',
            'status' => SaleStatus::Completed,
            'payment_method' => PaymentMethod::Cash,
            'total' => $total,
            'completed_at' => now(),
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'menu_name_snapshot' => 'Nasi Ayam',
            'quantity' => $qty,
            'unit_price_snapshot' => $total,
            'hpp_snapshot' => $hppPerPortion,
            'subtotal' => $total,
        ]);

        return $sale;
    }

    public function test_admin_can_view_report_and_pengelola_staf_cannot(): void
    {
        $this->actingUser();
        $this->get(route('reports.profit'))->assertOk()->assertSee('Laporan Keuntungan');

        foreach ([UserRole::Pengelola, UserRole::Staf] as $role) {
            $this->actingUser($role);
            $this->get(route('reports.profit'))->assertForbidden();
        }
    }

    public function test_profit_math_uses_hpp_snapshot_and_expenses(): void
    {
        $this->actingUser();
        $this->completedMenuSale(total: 100000, hppPerPortion: 30000, qty: 2);

        $response = $this->get(route('reports.profit'));

        $response->assertOk();
        $response->assertViewHas('revenue', 100000.0);
        $response->assertViewHas('hpp', 60000.0);
        $response->assertViewHas('expenses', 50000.0);
        $response->assertViewHas('grossProfit', 40000.0);
        $response->assertViewHas('netProfit', -10000.0);
    }

    public function test_manual_sale_revenue_counted_but_hpp_marked_unavailable(): void
    {
        $this->actingUser();
        $this->completedMenuSale(total: 100000, hppPerPortion: 30000);
        Sale::create([
            'transaction_code' => 'TRX-MANUAL-TEST',
            'type' => 'manual',
            'status' => SaleStatus::Completed,
            'payment_method' => PaymentMethod::Cash,
            'total' => 25000,
            'completed_at' => now(),
        ]);

        $response = $this->get(route('reports.profit'));

        $response->assertOk()
            ->assertViewHas('manualRevenue', 25000.0)
            ->assertViewHas('revenue', 125000.0)
            ->assertViewHas('hpp', 30000.0)
            ->assertSee('HPP tidak tersedia');
    }

    public function test_pending_and_cancelled_sales_are_excluded(): void
    {
        $this->actingUser();
        $this->completedMenuSale(total: 100000, hppPerPortion: 30000);

        Sale::create([
            'transaction_code' => 'TRX-PENDING-TEST',
            'type' => 'manual',
            'status' => SaleStatus::Pending,
            'payment_method' => PaymentMethod::Qris,
            'total' => 999999,
        ]);
        Sale::create([
            'transaction_code' => 'TRX-CANCELLED-TEST',
            'type' => 'manual',
            'status' => SaleStatus::Cancelled,
            'payment_method' => PaymentMethod::Cash,
            'total' => 888888,
            'completed_at' => now(),
        ]);

        $this->get(route('reports.profit'))
            ->assertOk()
            ->assertViewHas('revenue', 100000.0)
            ->assertViewHas('transactionCount', 1);
    }

    public function test_empty_state_when_no_completed_sales(): void
    {
        $this->actingUser();
        Sale::query()->delete();
        Expense::query()->delete();

        $this->get(route('reports.profit'))
            ->assertOk()
            ->assertSee('Belum ada penjualan')
            ->assertViewHas('netProfit', 0.0);
    }

    public function test_old_data_still_appears_in_trend_and_all_period_summary(): void
    {
        $this->actingUser();

        Expense::query()->delete();
        $oldDate = now()->subDays(40);
        $sale = Sale::create([
            'transaction_code' => 'TRX-OLD-TEST',
            'type' => 'menu',
            'status' => SaleStatus::Completed,
            'payment_method' => PaymentMethod::Cash,
            'total' => 100000,
            'completed_at' => $oldDate,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'menu_name_snapshot' => 'Nasi Ayam',
            'quantity' => 1,
            'unit_price_snapshot' => 100000,
            'hpp_snapshot' => 30000,
            'subtotal' => 100000,
        ]);
        Expense::create([
            'expense_category_id' => ExpenseCategory::first()->id,
            'expense_date' => $oldDate,
            'amount' => 50000,
            'created_by' => null,
        ]);

        $this->get(route('reports.profit'))
            ->assertOk()
            ->assertViewHas('revenue', 100000.0)
            ->assertViewHas('expenses', 50000.0);

        $service = app(ProfitReportService::class);
        $this->assertCount(1, $service->dailyTrend(null, null));
    }

    public function test_empty_current_month_falls_back_to_latest_data_period(): void
    {
        $this->actingUser();

        // Hapus data "hari ini" dari setUp, lalu isi dengan data 40 hari lalu.
        Expense::query()->delete();
        $oldDate = now()->subDays(40);

        $sale = Sale::create([
            'transaction_code' => 'TRX-FALLBACK-TEST',
            'type' => 'manual',
            'status' => SaleStatus::Completed,
            'payment_method' => PaymentMethod::Cash,
            'total' => 75000,
            'completed_at' => $oldDate,
        ]);

        Expense::create([
            'expense_category_id' => ExpenseCategory::first()->id,
            'expense_date' => $oldDate,
            'amount' => 25000,
            'created_by' => null,
        ]);

        $response = $this->get(route('reports.profit', ['period' => 'bulanan']));

        $response->assertOk()
            ->assertViewHas('revenue', 75000.0)
            ->assertViewHas('expenses', 25000.0)
            ->assertSee('data terakhir');
    }

    public function test_admin_can_export_excel_and_pdf(): void
    {
        $this->actingUser();

        $this->get(route('reports.profit.excel'))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->get(route('reports.profit.pdf'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_pengelola_cannot_export_report(): void
    {
        $this->actingUser(UserRole::Pengelola);

        $this->get(route('reports.profit.excel'))->assertForbidden();
        $this->get(route('reports.profit.pdf'))->assertForbidden();
    }
}
