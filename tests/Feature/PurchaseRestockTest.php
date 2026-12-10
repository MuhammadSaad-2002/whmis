<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoicePostingService;
use App\Services\NumberSeriesService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PurchaseRestockTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemSeeder::class);
        $this->actingAs(User::factory()->create());

        $this->company = Company::create(['name' => 'Getz Pharma']);
        $this->product = Product::create([
            'name' => 'Panadol 500mg', 'company_id' => $this->company->id, 'trade_price' => 100,
        ]);
    }

    private function makePurchase(array $itemOverrides = []): PurchaseInvoice
    {
        $invoice = PurchaseInvoice::create([
            'invoice_number' => app(NumberSeriesService::class)->next('purchase_invoice'),
            'company_id' => $this->company->id, 'warehouse_id' => 1,
            'invoice_date' => now()->toDateString(), 'purchase_type' => 'credit',
        ]);
        $invoice->items()->create(array_merge([
            'product_id' => $this->product->id, 'batch_number' => 'B1',
            'quantity' => 100, 'bonus_quantity' => 0, 'purchase_rate' => 80, 'trade_price' => 100,
        ], $itemOverrides));

        return $invoice->refresh();
    }

    public function test_restock_adds_to_existing_batch_with_weighted_average_cost(): void
    {
        $posting = app(InvoicePostingService::class);

        // First purchase: 100 @ 80 → new batch, effective cost 80.
        $posting->postPurchase($this->makePurchase());
        $batch = Batch::firstOrFail();
        $this->assertEqualsWithDelta(100.0, (float) $batch->qty_available, 0.001);
        $this->assertEqualsWithDelta(80.0, (float) $batch->effective_cost, 0.001);

        // Restock the same batch with 100 @ 100 → available 200, avg cost 90.
        $restock = $this->makePurchase(['batch_number' => 'B1', 'purchase_rate' => 100, 'quantity' => 100]);
        $restock->items->first()->update(['batch_id' => $batch->id]);
        $posting->postPurchase($restock->refresh());

        $batch->refresh();
        $this->assertEqualsWithDelta(200.0, (float) $batch->qty_available, 0.001);
        $this->assertEqualsWithDelta(90.0, (float) $batch->effective_cost, 0.001); // (100*80 + 100*100)/200
        $this->assertSame(1, Batch::count(), 'Restock must not create a second batch');
        $this->assertSame($batch->id, (int) $restock->items->first()->batch_id);
    }

    public function test_new_batch_number_still_creates_a_separate_batch(): void
    {
        $posting = app(InvoicePostingService::class);
        $posting->postPurchase($this->makePurchase(['batch_number' => 'B1']));
        $posting->postPurchase($this->makePurchase(['batch_number' => 'B2']));

        $this->assertSame(2, Batch::count());
    }

    public function test_new_batch_defaults_use_posted_purchase_history_even_after_stock_runs_out(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->actingAs(User::role('Super Admin')->firstOrFail());
        $this->product->update(['purchase_price' => 91, 'trade_price' => 345, 'retail_price' => 400]);
        $posting = app(InvoicePostingService::class);
        $old = $posting->postPurchase($this->makePurchase(['purchase_rate' => 80.0125, 'trade_price' => 335.75, 'retail_price' => 395]));
        $oldLine = $old->items()->firstOrFail();
        $posting->postPurchase($this->makePurchase(['batch_number' => 'OLDER-RATES', 'purchase_rate' => 72]));
        // An older batch was restocked more recently: batch IDs do not identify the latest purchase.
        $restock = $posting->postPurchase($this->makePurchase(['batch_id' => $oldLine->batch_id, 'purchase_rate' => 80.0125,
            'trade_price' => 335.75, 'retail_price' => 395]));
        $restockLine = $restock->items()->firstOrFail();
        Batch::whereKey($oldLine->batch_id)->update(['qty_available' => 0]);
        foreach (['is_loan', 'is_sample'] as $flag) {
            Batch::create(['product_id' => $this->product->id, 'warehouse_id' => 1, 'batch_number' => strtoupper($flag), $flag => true]);
        }
        $this->makePurchase(['batch_number' => 'DRAFT', 'purchase_rate' => 60]);
        $cancelled = $posting->postPurchase($this->makePurchase(['batch_number' => 'VOID', 'purchase_rate' => 50]));
        $posting->cancelPurchase($cancelled);
        $otherWarehouse = Warehouse::create(['name' => 'Other Warehouse', 'code' => 'OTHER']);
        $other = $this->makePurchase(['batch_number' => 'OTHER', 'purchase_rate' => 42]);
        $other->update(['warehouse_id' => $otherWarehouse->id]);
        $posting->postPurchase($other);

        $search = ['q' => $this->product->name, 'warehouse_id' => 1];
        $url = route('lookup.purchase-products', $search);
        $this->getJson($url)->assertOk()->assertJsonPath('0.purchase_price', 80.0125)
            ->assertJsonPath('0.trade_price', 335.75)->assertJsonPath('0.retail_price', 395);
        $this->getJson(route('lookup.products', $search))->assertOk()->assertJsonPath('0.purchase_price', 91);
        $this->getJson(route('lookup.all-batches', ['product' => $this->product, 'warehouse_id' => 1]))->assertOk()
            ->assertJsonMissing(['batch_number' => 'IS_LOAN'])->assertJsonMissing(['batch_number' => 'IS_SAMPLE'])
            ->assertJsonFragment(['batch_number' => 'B1', 'qty_available' => 0]);

        // A changed draft must not affect defaults until posted; a newly posted batch must not reprice B1.
        $new = $this->makePurchase(['batch_number' => 'B2', 'purchase_rate' => 86.25, 'trade_price' => 350.5, 'retail_price' => 410]);
        $this->getJson($url)->assertOk()->assertJsonPath('0.purchase_price', 80.0125);
        $new = $posting->postPurchase($new);
        $this->getJson($url)->assertOk()->assertJsonPath('0.purchase_price', 86.25)
            ->assertJsonPath('0.trade_price', 350.5)->assertJsonPath('0.retail_price', 410);
        $this->assertEquals(86.25, $new->items()->firstOrFail()->batch->purchase_rate);
        $this->assertSame('80.0125', $oldLine->refresh()->purchase_rate);
        $this->assertSame('80.0125', $restockLine->refresh()->purchase_rate);
        $this->assertSame('335.75', $oldLine->batch()->firstOrFail()->trade_price);
    }

    public function test_purchase_search_uses_product_defaults_without_posted_history_and_is_not_available_to_bookers(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->product->update(['purchase_price' => 95, 'trade_price' => 120, 'retail_price' => 140]);
        $url = route('lookup.purchase-products', ['q' => $this->product->name]);

        $this->actingAs(User::role('Super Admin')->firstOrFail())->getJson($url)->assertOk()
            ->assertJsonPath('0.purchase_price', 95)->assertJsonPath('0.trade_price', 120)->assertJsonPath('0.retail_price', 140);

        $booker = User::factory()->create()->assignRole('Booker');
        $booker->givePermissionTo(['purchases.view', 'purchases.create']);
        $this->actingAs($booker)->getJson($url)->assertForbidden();
    }

    public function test_posting_a_saved_draft_cannot_restock_a_loan_batch(): void
    {
        $loanBatch = Batch::create(['product_id' => $this->product->id, 'warehouse_id' => 1, 'batch_number' => 'LOAN', 'is_loan' => true]);
        $draft = $this->makePurchase(['batch_id' => $loanBatch->id, 'batch_number' => $loanBatch->batch_number]);

        try {
            app(InvoicePostingService::class)->postPurchase($draft);
            $this->fail('A loan batch must not be restocked.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Sample and loan batches cannot be restocked', $exception->getMessage());
            $this->assertTrue($draft->refresh()->isDraft());
            $this->assertSame('0.00', $loanBatch->refresh()->qty_available);
        }
    }

    public function test_cancelling_a_restock_removes_only_that_receipt(): void
    {
        $posting = app(InvoicePostingService::class);

        $posting->postPurchase($this->makePurchase()); // 100 @ 80
        $batch = Batch::firstOrFail();

        $restock = $this->makePurchase(['purchase_rate' => 100, 'quantity' => 100]); // +100 @ 100
        $restock->items->first()->update(['batch_id' => $batch->id]);
        $posting->postPurchase($restock->refresh()); // avail 200, cost 90

        // Cancel the restock → back to 100 available at cost 80.
        $posting->cancelPurchase($restock->refresh());
        $batch->refresh();
        $this->assertEqualsWithDelta(100.0, (float) $batch->qty_available, 0.001);
        $this->assertEqualsWithDelta(80.0, (float) $batch->effective_cost, 0.001);
        $this->assertSame('cancelled', $restock->refresh()->status);
    }

    public function test_cancel_blocked_when_restocked_units_already_sold(): void
    {
        $posting = app(InvoicePostingService::class);

        $posting->postPurchase($this->makePurchase()); // 100
        $batch = Batch::firstOrFail();

        $restock = $this->makePurchase(['quantity' => 100]); // +100 → 200
        $restock->items->first()->update(['batch_id' => $batch->id]);
        $posting->postPurchase($restock->refresh());

        // Sell 150 → only 50 left, less than the restock's 100 units.
        $this->product->refresh();
        app(\App\Services\InventoryService::class)->consumeFifo($this->product->id, 1, 150, $restock);

        $this->expectException(RuntimeException::class);
        $posting->cancelPurchase($restock->refresh());
    }
}
