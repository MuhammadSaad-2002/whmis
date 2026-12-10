<?php

namespace App\Services;

use App\Models\PurchaseInvoice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PurchasePriceLookup
{
    /** Latest posted receipt prices per product, independent of how much stock remains. */
    public function latestForProducts(array $productIds, int $warehouseId): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        $receipts = DB::table('purchase_invoice_items as item')
            ->join('purchase_invoices as invoice', 'invoice.id', '=', 'item.purchase_invoice_id')
            ->leftJoin('batches as batch', 'batch.id', '=', 'item.batch_id')
            ->where('invoice.status', PurchaseInvoice::STATUS_POSTED)
            ->where('invoice.warehouse_id', $warehouseId)
            ->whereIntegerInRaw('item.product_id', $productIds)
            ->where(fn ($query) => $query->whereNull('item.batch_id')
                ->orWhere(fn ($normal) => $normal->where('batch.is_sample', false)->where('batch.is_loan', false)))
            ->select(['item.product_id', 'item.purchase_rate', 'item.trade_price', 'item.retail_price'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY item.product_id ORDER BY COALESCE(invoice.posted_at, invoice.invoice_date) DESC, invoice.id DESC, item.sort_order DESC, item.id DESC) AS price_rank');

        return DB::query()->fromSub($receipts, 'receipts')->where('price_rank', 1)->get()->keyBy('product_id');
    }
}
