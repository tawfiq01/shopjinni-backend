<?php

namespace Tests\Feature;

use App\Domain\Branches\Models\Branch;
use App\Domain\Catalog\Models\ProductModel;
use App\Domain\Catalog\Models\ProductType;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Models\ProductVariantColor;
use App\Domain\Companies\Models\Company;
use App\Domain\Customers\Models\Customer;
use App\Domain\Purchasing\Models\Distributor;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Company $company;

    private function bootLedger(): void
    {
        // Seeded (and the branch created) only now, after actingAs() —
        // every one of these belongs to a tenant model, whose
        // BelongsToCompany scope resolves the company from the now-
        // authenticated user.
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(PaymentMethodSeeder::class);
        $this->branch = Branch::firstOrCreate(['name' => 'Main Branch'], ['is_main' => true]);
        auth()->user()->update(['branch_id' => $this->branch->id]);
    }

    private function actingAsAdmin(): User
    {
        foreach (['pos.sell', 'purchases.manage', 'reports.view', 'reports.view-cost', 'distributors.manage', 'customers.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $this->company = $this->createCompany('Test Company');
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $this->assignCompanyRole($this->company, $user, 'Admin', ['pos.sell', 'purchases.manage', 'reports.view', 'reports.view-cost', 'distributors.manage', 'customers.manage']);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function actingAsSalesperson(): User
    {
        foreach (['pos.sell', 'reports.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
        $this->assignCompanyRole($this->company, $user, 'Salesperson', ['pos.sell', 'reports.view']);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function nonImeiSku(): ProductVariantColor
    {
        $type = ProductType::factory()->create(['imei_tracking_default' => false]);

        return ProductVariantColor::factory()->create([
            'reorder_level' => 3,
            'product_variant_id' => ProductVariant::factory()->create([
                'product_model_id' => ProductModel::factory()->create(['product_type_id' => $type->id])->id,
            ])->id,
        ]);
    }

    private function imeiSku(): ProductVariantColor
    {
        $type = ProductType::factory()->create(['imei_tracking_default' => true]);

        return ProductVariantColor::factory()->create([
            'product_variant_id' => ProductVariant::factory()->create([
                'product_model_id' => ProductModel::factory()->create(['product_type_id' => $type->id])->id,
            ])->id,
        ]);
    }

    public function test_dashboard_summary_aggregates_todays_sales_dues_and_low_stock(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku(); // reorder_level = 3
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 4, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $this->postJson('/api/customers', ['name' => 'Due Customer', 'mobile' => '017', 'opening_balance' => 500])
            ->assertCreated();

        $adminResponse = $this->getJson('/api/dashboard/summary')->assertOk();
        $this->assertEquals(1600.0, $adminResponse->json('today.sales_total'));
        $this->assertSame(1, $adminResponse->json('today.sales_count'));
        $this->assertEquals(600.0, $adminResponse->json('today.profit'));
        $this->assertEquals(1600.0, $adminResponse->json('this_month.sales_total'));
        $this->assertEquals(500.0, $adminResponse->json('total_customer_due'));
        // 4 purchased - 2 sold = 2 remaining, reorder_level = 3 → low stock.
        $this->assertSame(1, $adminResponse->json('low_stock_count'));

        $this->actingAsSalesperson();
        $spResponse = $this->getJson('/api/dashboard/summary')->assertOk();
        $spResponse->assertJsonMissingPath('today.profit');
    }

    public function test_stock_report_includes_product_type_and_searches_by_brand_and_color(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();

        $type = ProductType::factory()->create(['name' => 'Accessory', 'imei_tracking_default' => false]);
        $brand = \App\Domain\Catalog\Models\Brand::factory()->create(['name' => 'SearchBrand']);
        $color = \App\Domain\Catalog\Models\Color::factory()->create(['name' => 'Midnight']);
        $sku = ProductVariantColor::factory()->create([
            'color_id' => $color->id,
            'product_variant_id' => ProductVariant::factory()->create([
                'ram' => '12GB',
                'storage' => '256GB',
                'product_model_id' => ProductModel::factory()->create([
                    'product_type_id' => $type->id,
                    'brand_id' => $brand->id,
                ])->id,
            ])->id,
        ]);

        $response = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($response->json('data'))->firstWhere('sku_id', $sku->id);
        $this->assertSame('Accessory', $row['product_type']);
        $this->assertSame('12GB / 256GB', $row['variant_label']);

        $byBrand = $this->getJson('/api/reports/stock?search=SearchBrand')->assertOk();
        $this->assertTrue(collect($byBrand->json('data'))->contains('sku_id', $sku->id));

        $byColor = $this->getJson('/api/reports/stock?search=Midnight')->assertOk();
        $this->assertTrue(collect($byColor->json('data'))->contains('sku_id', $sku->id));

        $noMatch = $this->getJson('/api/reports/stock?search=NoSuchProductXYZ')->assertOk();
        $this->assertFalse(collect($noMatch->json('data'))->contains('sku_id', $sku->id));
    }

    public function test_stock_report_flags_low_stock(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku(); // reorder_level = 3
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_cost' => 500]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($response->json('data'))->firstWhere('sku_id', $sku->id);

        $this->assertSame(2, $row['quantity']);
        $this->assertTrue($row['is_low_stock']);
    }

    public function test_stock_report_prorates_batch_discount_across_remaining_quantity(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        // Batch discount is a lump sum for the whole line (100 off 10 units
        // @ 500 each), so each unit "carries" 10 of that discount.
        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 10, 'unit_cost' => 500, 'discount' => 100]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 4, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 3200]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($response->json('data'))->firstWhere('sku_id', $sku->id);

        $this->assertSame(6, $row['quantity']);
        $this->assertEquals(60.0, $row['discount']); // (100 / 10) * 6 remaining
    }

    public function test_stock_report_breaks_out_demo_unit_count(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->imeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'quantity' => 3,
                'unit_cost' => 24000,
                'imeis' => [
                    ['imei1' => '600000000000001'],
                    ['imei1' => '600000000000002', 'is_demo' => true],
                    ['imei1' => '600000000000003', 'is_demo' => true],
                ],
            ]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($response->json('data'))->firstWhere('sku_id', $sku->id);

        $this->assertSame(3, $row['quantity']);
        $this->assertSame(2, $row['demo_quantity']);
    }

    public function test_stock_report_breaks_out_demo_quantity_for_non_imei_skus(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'quantity' => 10,
                'demo_quantity' => 4,
                'unit_cost' => 500,
            ]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($response->json('data'))->firstWhere('sku_id', $sku->id);

        $this->assertSame(10, $row['quantity']);
        $this->assertSame(4, $row['demo_quantity']);
    }

    public function test_sales_report_summary_totals_and_hides_profit_from_salesperson(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $adminResponse = $this->getJson('/api/reports/sales/summary')->assertOk();
        $this->assertEquals(1600.0, $adminResponse->json('total_sales'));
        $this->assertEquals(600.0, $adminResponse->json('total_profit'));

        $this->actingAsSalesperson();
        $spResponse = $this->getJson('/api/reports/sales/summary')->assertOk();
        $spResponse->assertJsonMissingPath('total_profit');
    }

    public function test_sales_details_report_lists_line_items_and_hides_cost_from_salesperson(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $adminResponse = $this->getJson('/api/reports/sales/details')->assertOk();
        $this->assertSame(2, $adminResponse->json('total_quantity'));
        $this->assertEquals(1600.0, $adminResponse->json('total_sales'));
        $this->assertEquals(600.0, $adminResponse->json('total_profit'));
        $rows = $adminResponse->json('rows');
        $this->assertCount(1, $rows);
        $this->assertEquals(600.0, $rows[0]['profit']);
        $this->assertEquals(500.0, $rows[0]['unit_cost']);

        $this->actingAsSalesperson();
        $spResponse = $this->getJson('/api/reports/sales/details')->assertOk();
        $spResponse->assertJsonMissingPath('total_profit');
        $this->assertArrayNotHasKey('unit_cost', $spResponse->json('rows.0'));
        $this->assertArrayNotHasKey('profit', $spResponse->json('rows.0'));
    }

    public function test_sales_details_export_downloads_an_xlsx_workbook(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $response = $this->get('/api/reports/sales/details/export');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertNotEmpty($response->streamedContent());
    }

    public function test_sales_details_export_downloads_a_pdf(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $response = $this->get('/api/reports/sales/details/export/pdf');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_purchase_report_requires_cost_visibility_permission(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/purchases/summary')->assertOk();
        $this->assertEquals(2500.0, $response->json('total_purchases'));

        $this->actingAsSalesperson();
        $this->getJson('/api/reports/purchases/summary')->assertForbidden();
    }

    public function test_purchase_report_breaks_down_by_product_and_exposes_price_history(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributorA = Distributor::factory()->create(['name' => 'Distributor A']);
        $distributorB = Distributor::factory()->create(['name' => 'Distributor B']);

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributorA->id,
            'purchase_date' => now()->subDays(2)->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 3, 'unit_cost' => 500, 'discount' => 30]],
        ])->assertCreated();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributorB->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_cost' => 550]],
        ])->assertCreated();

        $summary = $this->getJson('/api/reports/purchases/summary')->assertOk();
        $productRow = collect($summary->json('by_product'))->firstWhere('sku_id', $sku->id);
        $this->assertSame(5, $productRow['quantity']);
        $this->assertEquals(1500.0 - 30.0 + 1100.0, $productRow['total']); // (3*500 - 30) + 2*550
        $this->assertEquals(30.0, $productRow['discount']);
        $this->assertEquals(30.0, $summary->json('total_discount'));

        $history = $this->getJson("/api/reports/purchases/price-history?sku_id={$sku->id}")->assertOk();
        $rows = $history->json('data');
        $this->assertCount(2, $rows);
        // Newest batch (Distributor B, 550) first — ordered by id desc.
        $this->assertEquals(550.0, $rows[0]['unit_cost']);
        $this->assertEquals(0.0, $rows[0]['discount']);
        $this->assertSame('Distributor B', $rows[0]['distributor_name']);
        $this->assertEquals(500.0, $rows[1]['unit_cost']);
        $this->assertEquals(30.0, $rows[1]['discount']);
        $this->assertSame('Distributor A', $rows[1]['distributor_name']);

        $this->actingAsSalesperson();
        $this->getJson("/api/reports/purchases/price-history?sku_id={$sku->id}")->assertForbidden();
    }

    public function test_distributor_wise_purchase_report_groups_invoices_and_items_by_distributor(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributorA = Distributor::factory()->create(['name' => 'Distributor A']);
        $distributorB = Distributor::factory()->create(['name' => 'Distributor B']);

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributorA->id,
            'purchase_date' => now()->subDays(1)->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 3, 'unit_cost' => 500, 'discount' => 50]],
            'payments' => [],
        ])->assertCreated();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributorB->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_cost' => 550]],
            'payments' => [],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/purchases/by-distributor')->assertOk();
        $this->assertSame(2, $response->json('invoice_count'));
        $this->assertEquals(1500.0 - 50.0 + 1100.0, $response->json('total_purchases'));
        $this->assertEquals(50.0, $response->json('total_discount'));

        $distributors = collect($response->json('distributors'));
        $rowA = $distributors->firstWhere('distributor_name', 'Distributor A');
        $this->assertSame(1, $rowA['invoice_count']);
        $this->assertSame(3, $rowA['total_quantity']);
        $this->assertEquals(1450.0, $rowA['total_purchases']);
        $this->assertEquals(50.0, $rowA['total_discount']);
        $this->assertCount(1, $rowA['invoices']);
        $this->assertCount(1, $rowA['invoices'][0]['items']);
        $this->assertSame(3, $rowA['invoices'][0]['items'][0]['quantity']);
        $this->assertEquals(50.0, $rowA['invoices'][0]['items'][0]['discount']);

        $rowB = $distributors->firstWhere('distributor_name', 'Distributor B');
        $this->assertSame(2, $rowB['total_quantity']);
        $this->assertEquals(1100.0, $rowB['total_purchases']);
        $this->assertEquals(0.0, $rowB['total_discount']);

        $this->actingAsSalesperson();
        $this->getJson('/api/reports/purchases/by-distributor')->assertForbidden();
    }

    public function test_distributor_wise_purchase_export_downloads_an_xlsx_workbook(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $response = $this->get('/api/reports/purchases/by-distributor/export/excel');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertNotEmpty($response->streamedContent());
    }

    public function test_distributor_wise_purchase_export_downloads_a_pdf(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $response = $this->get('/api/reports/purchases/by-distributor/export/pdf');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_due_report_lists_only_non_zero_balances(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();

        $this->postJson('/api/customers', ['name' => 'Due Customer', 'mobile' => '017', 'opening_balance' => 1500])
            ->assertCreated();
        $this->postJson('/api/customers', ['name' => 'Settled Customer', 'mobile' => '018'])
            ->assertCreated();

        $response = $this->getJson('/api/reports/dues')->assertOk();
        $names = collect($response->json('customers'))->pluck('name');

        $this->assertTrue($names->contains('Due Customer'));
        $this->assertFalse($names->contains('Settled Customer'));
        $this->assertEquals(1500.0, $response->json('total_customer_due'));
    }

    public function test_cash_position_reflects_payments(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();
        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 2500]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/cash-position')->assertOk();
        $cashRow = collect($response->json('data'))->firstWhere('method', 'Cash');

        $this->assertEquals(-2500.0, $cashRow['balance']);
    }

    public function test_stock_report_includes_valuation_but_hides_it_from_salesperson(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 4, 'unit_cost' => 500]],
        ])->assertCreated();

        $adminResponse = $this->getJson('/api/reports/stock')->assertOk();
        $row = collect($adminResponse->json('data'))->firstWhere('sku_id', $sku->id);
        $this->assertEquals(2000.0, $row['value']); // 4 * 500
        $this->assertEquals(2000.0, $adminResponse->json('total_value'));

        $this->actingAsSalesperson();
        $spResponse = $this->getJson('/api/reports/stock')->assertOk();
        $spRow = collect($spResponse->json('data'))->firstWhere('sku_id', $sku->id);
        $this->assertArrayNotHasKey('value', $spRow);
        $spResponse->assertJsonMissingPath('total_value');
    }

    public function test_stock_movements_report_lists_quantity_sku_ledger_and_hides_cost_from_salesperson(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $adminResponse = $this->getJson("/api/reports/stock-movements?sku_id={$sku->id}")->assertOk();
        $movements = $adminResponse->json('movements');
        $this->assertSame(['purchase', 'sale'], collect($movements)->pluck('type')->all());
        $this->assertSame(5, $movements[0]['quantity_change']);
        $this->assertSame(-2, $movements[1]['quantity_change']);
        $this->assertEquals(500, $movements[0]['unit_cost']);

        $this->actingAsSalesperson();
        $spResponse = $this->getJson("/api/reports/stock-movements?sku_id={$sku->id}")->assertOk();
        $this->assertArrayNotHasKey('unit_cost', $spResponse->json('movements')[0]);
    }

    public function test_stock_movements_report_rejects_imei_tracked_sku(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->imeiSku();

        $this->getJson("/api/reports/stock-movements?sku_id={$sku->id}")->assertStatus(422);
    }

    public function test_sales_report_breaks_down_by_model_and_color(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 3, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 2400]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/sales/summary')->assertOk();

        $modelRow = collect($response->json('by_model'))->first();
        $this->assertSame(3, $modelRow['quantity']);
        $this->assertEquals(2400.0, $modelRow['total']);

        $colorRow = collect($response->json('by_color'))->first();
        $this->assertSame(3, $colorRow['quantity']);
        $this->assertEquals(2400.0, $colorRow['total']);
    }

    public function test_sales_report_breaks_down_by_category(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();

        $smartType = ProductType::factory()->create(['name' => 'Smart Phone']);
        $smartSku = ProductVariantColor::factory()->create([
            'product_variant_id' => ProductVariant::factory()->create([
                'product_model_id' => ProductModel::factory()->create(['product_type_id' => $smartType->id])->id,
            ])->id,
        ]);

        $featureType = ProductType::factory()->create(['name' => 'Feature Phone']);
        $featureSku = ProductVariantColor::factory()->create([
            'product_variant_id' => ProductVariant::factory()->create([
                'product_model_id' => ProductModel::factory()->create(['product_type_id' => $featureType->id])->id,
            ])->id,
        ]);

        $distributor = Distributor::factory()->create();
        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [
                ['product_variant_color_id' => $smartSku->id, 'quantity' => 5, 'unit_cost' => 500],
                ['product_variant_color_id' => $featureSku->id, 'quantity' => 5, 'unit_cost' => 200],
            ],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [
                ['product_variant_color_id' => $smartSku->id, 'quantity' => 3, 'unit_price' => 800],
                ['product_variant_color_id' => $featureSku->id, 'quantity' => 2, 'unit_price' => 300],
            ],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 3000]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/sales/summary')->assertOk();

        $categories = collect($response->json('by_category'));
        $smartRow = $categories->firstWhere('category_name', 'Smart Phone');
        $this->assertSame(3, $smartRow['quantity']);
        $this->assertEquals(2400.0, $smartRow['total']);
        $this->assertCount(1, $smartRow['models']);

        $featureRow = $categories->firstWhere('category_name', 'Feature Phone');
        $this->assertSame(2, $featureRow['quantity']);
        $this->assertEquals(600.0, $featureRow['total']);
    }

    public function test_sales_summary_export_downloads_an_xlsx_workbook(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $response = $this->get('/api/reports/sales/summary/export/excel');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertNotEmpty($response->streamedContent());
    }

    public function test_sales_summary_export_downloads_a_pdf(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        $response = $this->get('/api/reports/sales/summary/export/pdf');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_sales_report_breaks_down_by_salesperson_and_customer(): void
    {
        $admin = $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->nonImeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 5, 'unit_cost' => 500]],
        ])->assertCreated();

        $customer = Customer::factory()->create(['name' => 'Report Customer']);
        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();

        $this->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 2, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1600]],
        ])->assertCreated();

        // Walk-in sale (no customer_id) so the "Walk-in" bucket is exercised too.
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [['product_variant_color_id' => $sku->id, 'quantity' => 1, 'unit_price' => 800]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 800]],
        ])->assertCreated();

        $response = $this->getJson('/api/reports/sales/summary')->assertOk();

        $salespersonRow = collect($response->json('by_salesperson'))->firstWhere('name', $admin->name);
        $this->assertNotNull($salespersonRow);
        $this->assertSame(2, $salespersonRow['count']);
        $this->assertEquals(2400.0, $salespersonRow['total']);

        $customerRow = collect($response->json('by_customer'))->firstWhere('name', 'Report Customer');
        $this->assertSame(1, $customerRow['count']);
        $this->assertEquals(1600.0, $customerRow['total']);

        $walkInRow = collect($response->json('by_customer'))->firstWhere('name', 'Walk-in');
        $this->assertSame(1, $walkInRow['count']);
        $this->assertEquals(800.0, $walkInRow['total']);
    }

    public function test_imei_history_shows_full_lifecycle_and_hides_cost_from_salesperson(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->imeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'quantity' => 1,
                'unit_cost' => 24000,
                'imeis' => [['imei1' => '400000000000001']],
            ]],
        ])->assertCreated();

        $cash = \App\Domain\Accounting\Models\PaymentMethod::where('name', 'Cash')->firstOrFail();
        $unit = \App\Domain\Inventory\Models\ImeiUnit::where('imei1', '400000000000001')->firstOrFail();
        $this->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'imei_unit_id' => $unit->id,
                'quantity' => 1,
                'unit_price' => 25000,
            ]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 25000]],
        ])->assertCreated();

        $adminResponse = $this->getJson('/api/reports/imei-history?imei=400000000000001')->assertOk();
        $this->assertSame('sold', $adminResponse->json('unit.status'));
        $this->assertEquals(24000, $adminResponse->json('unit.purchase_cost'));
        $types = collect($adminResponse->json('movements'))->pluck('type');
        $this->assertSame(['purchase', 'sale'], $types->all());
        $saleMovement = collect($adminResponse->json('movements'))
            ->firstWhere('type', 'sale');
        $this->assertEquals(25000, $saleMovement['sale_unit_price']);
        $this->assertEquals(25000, $saleMovement['sale_total']);
        $this->assertNotEmpty($saleMovement['sale_date']);
        $this->assertNotEmpty($saleMovement['sale_invoice_number']);

        $this->actingAsSalesperson();
        $spResponse = $this->getJson('/api/reports/imei-history?imei=400000000000001')->assertOk();
        $spResponse->assertJsonMissingPath('unit.purchase_cost');
        $spSale = collect($spResponse->json('movements'))->firstWhere('type', 'sale');
        $this->assertEquals(25000, $spSale['sale_total']);
    }

    public function test_imei_history_returns_404_for_unknown_imei(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();

        $this->getJson('/api/reports/imei-history?imei=999999999999999')->assertNotFound();
    }

    public function test_imei_history_matches_an_unambiguous_partial_imei(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->imeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'quantity' => 1,
                'unit_cost' => 24000,
                'imeis' => [['imei1' => '400000000000001']],
            ]],
        ])->assertCreated();

        // POS matches IMEIs with a `like` substring search, so staff are
        // used to typing/scanning only part of the number — the report
        // should resolve the same partial value when it's unambiguous.
        $response = $this->getJson('/api/reports/imei-history?imei=0000000001')->assertOk();
        $this->assertSame('400000000000001', $response->json('unit.imei1'));
    }

    public function test_imei_history_rejects_an_ambiguous_partial_imei(): void
    {
        $this->actingAsAdmin();
        $this->bootLedger();
        $sku = $this->imeiSku();
        $distributor = Distributor::factory()->create();

        $this->postJson('/api/purchases', [
            'distributor_id' => $distributor->id,
            'purchase_date' => now()->toDateString(),
            'items' => [[
                'product_variant_color_id' => $sku->id,
                'quantity' => 2,
                'unit_cost' => 24000,
                'imeis' => [
                    ['imei1' => '400000000000001'],
                    ['imei1' => '400000000000002'],
                ],
            ]],
        ])->assertCreated();

        $this->getJson('/api/reports/imei-history?imei=40000000000000')
            ->assertStatus(422);
    }
}
