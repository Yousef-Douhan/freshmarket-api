<?php

namespace App\Services\Reports;

use App\Support\Money;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * تقرير المشتريات: حسب المورد وحسب المنتج. الفواتير الملغاة مستبعدة.
 * تكلفة المنتج = إجمالي البند − حصته من الخصم + حصته من المصاريف الإضافية (التكلفة الواصلة).
 */
class PurchaseReportService
{
    /** @return array<string, mixed> */
    public function summary(int $branchId, ReportPeriod $period, ?int $supplierId = null): array
    {
        $base = DB::table('purchases')
            ->where('purchases.branch_id', $branchId)
            ->where('purchases.status', 'received')
            ->where('purchases.purchased_at', '>=', $period->startUtc())
            ->where('purchases.purchased_at', '<', $period->endUtc())
            ->when($supplierId !== null, fn ($q) => $q->where('purchases.supplier_id', $supplierId));

        $bySupplier = (clone $base)
            ->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->groupBy('purchases.supplier_id', 'suppliers.name')
            ->selectRaw('purchases.supplier_id, suppliers.name, COUNT(*) AS invoices, SUM(purchases.total) AS total, SUM(purchases.paid_amount) AS paid, SUM(purchases.balance_due) AS due')
            ->orderByRaw('SUM(purchases.total) DESC')
            ->get();

        $byProduct = (clone $base)
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->groupBy('purchase_items.product_id', 'products.name_ar', 'units.code')
            ->selectRaw('purchase_items.product_id, products.name_ar, units.code AS unit_code,
                SUM(purchase_items.base_quantity) AS qty,
                SUM(purchase_items.line_total - purchase_items.discount_share + purchase_items.extra_cost_share) AS cost')
            ->orderByRaw('cost DESC')
            ->get();

        $totals = new Sums(['total', 'paid', 'due']);
        $invoices = 0;
        foreach ($bySupplier as $s) {
            $totals->add('total', $s->total)->add('paid', $s->paid)->add('due', $s->due);
            $invoices += (int) $s->invoices;
        }

        return [
            'by_supplier' => $bySupplier->map(fn ($s) => [
                'supplier_id' => $s->supplier_id,
                'name' => $s->name,
                'invoices_count' => (int) $s->invoices,
                'total' => Money::str(Money::of($s->total)),
                'paid' => Money::str(Money::of($s->paid)),
                'balance_due' => Money::str(Money::of($s->due)),
            ])->all(),
            'by_product' => $byProduct->map(function ($p) {
                $qty = Money::of($p->qty);
                $cost = Money::of($p->cost);

                return [
                    'product_id' => $p->product_id,
                    'product_name_ar' => $p->name_ar,
                    'unit_code' => $p->unit_code,
                    'quantity' => Money::str($qty, 3),
                    'total_cost' => Money::str($cost),
                    'average_unit_cost' => $qty->isZero() ? null : (string) $cost->dividedBy($qty, 4, RoundingMode::HalfUp),
                ];
            })->all(),
            'totals' => ['invoices_count' => $invoices, ...$totals->toStrings()],
        ];
    }
}
