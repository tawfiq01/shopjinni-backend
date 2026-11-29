<?php

namespace App\Domain\Reports\Http\Controllers;

use App\Domain\Purchasing\Models\PurchaseInvoice;
use App\Domain\Purchasing\Models\PurchaseItem;
use App\Domain\Subscriptions\Support\SubscriptionFeatureGate;
use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PurchaseReportController extends Controller
{
    public function summary(Request $request)
    {
        $from = ($request->date('from') ?? now()->subDays(29))->startOfDay();
        $to = ($request->date('to') ?? now())->endOfDay();

        // Bounds are full timestamps, not 'Y-m-d' strings — see
        // SalesReportController for why (SQLite date-column quirk).
        $invoices = PurchaseInvoice::with(['distributor', 'items.sku.variant.model.brand', 'items.sku.color'])
            ->whereBetween('purchase_date', [$from, $to])
            ->get();

        $byDistributor = $invoices->groupBy('distributor_id')
            ->map(fn ($group) => [
                'distributor_id' => $group->first()->distributor_id,
                'distributor_name' => $group->first()->distributor->name,
                'total' => round((float) $group->sum('total'), 2),
                'count' => $group->count(),
            ])
            ->sortByDesc('total')
            ->values();

        $byProduct = $invoices->flatMap(fn ($invoice) => $invoice->items)
            ->groupBy('product_variant_color_id')
            ->map(function ($items) {
                $sku = $items->first()->sku;
                $model = $sku->variant->model;
                $quantity = $items->sum('quantity');
                $total = (float) $items->sum('line_total');

                return [
                    'sku_id' => $sku->id,
                    'display_name' => sprintf(
                        '%s %s %s (%s)',
                        $model->brand->name,
                        $model->name,
                        $sku->variant->label(),
                        $sku->color->name,
                    ),
                    'quantity' => $quantity,
                    'discount' => round((float) $items->sum('discount'), 2),
                    'total' => round($total, 2),
                    'avg_unit_cost' => $quantity > 0 ? round($total / $quantity, 2) : 0.0,
                ];
            })
            ->sortByDesc('total')
            ->values();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'invoice_count' => $invoices->count(),
            'total_purchases' => round((float) $invoices->sum('total'), 2),
            'total_discount' => round((float) $invoices->sum('discount'), 2),
            'total_due' => round((float) $invoices->sum('due_amount'), 2),
            'by_distributor' => $byDistributor,
            'by_product' => $byProduct,
        ]);
    }

    /**
     * Purchase register grouped Distributor > Invoice > line item, for the
     * "Distributor-wise Purchase Report" screen and its exports.
     */
    public function distributorWise(Request $request)
    {
        return response()->json($this->buildDistributorWiseData($request));
    }

    private function buildDistributorWiseData(Request $request): array
    {
        $from = ($request->date('from') ?? now()->subDays(29))->startOfDay();
        $to = ($request->date('to') ?? now())->endOfDay();

        // Bounds are full timestamps, not 'Y-m-d' strings — see
        // SalesReportController for why (SQLite date-column quirk).
        $invoices = PurchaseInvoice::with(['distributor', 'items.sku.variant.model.brand', 'items.sku.color'])
            ->whereBetween('purchase_date', [$from, $to])
            ->orderBy('purchase_date')
            ->get();

        $distributors = $invoices->groupBy('distributor_id')
            ->map(function ($group) {
                $invoiceRows = $group->map(function (PurchaseInvoice $invoice) {
                    $items = $invoice->items->map(function (PurchaseItem $item) {
                        $model = $item->sku->variant->model;

                        return [
                            'display_name' => sprintf(
                                '%s %s %s (%s)',
                                $model->brand->name,
                                $model->name,
                                $item->sku->variant->label(),
                                $item->sku->color->name,
                            ),
                            'sku' => $item->sku->sku,
                            'quantity' => $item->quantity,
                            'unit_cost' => (float) $item->unit_cost,
                            'discount' => (float) $item->discount,
                            'line_total' => (float) $item->line_total,
                        ];
                    })->values();

                    return [
                        'invoice_number' => $invoice->invoice_number,
                        'purchase_date' => $invoice->purchase_date->toDateString(),
                        'quantity' => $items->sum('quantity'),
                        'subtotal' => round((float) $invoice->subtotal, 2),
                        'discount' => round((float) $invoice->discount, 2),
                        'total' => round((float) $invoice->total, 2),
                        'paid_amount' => round((float) $invoice->paid_amount, 2),
                        'due_amount' => round((float) $invoice->due_amount, 2),
                        'items' => $items,
                    ];
                })->values();

                return [
                    'distributor_id' => $group->first()->distributor_id,
                    'distributor_name' => $group->first()->distributor->name,
                    'invoice_count' => $group->count(),
                    'total_quantity' => $invoiceRows->sum('quantity'),
                    'total_purchases' => round((float) $group->sum('total'), 2),
                    'total_discount' => round((float) $group->sum('discount'), 2),
                    'total_due' => round((float) $group->sum('due_amount'), 2),
                    'invoices' => $invoiceRows,
                ];
            })
            ->sortByDesc('total_purchases')
            ->values();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'invoice_count' => $invoices->count(),
            'total_purchases' => round((float) $invoices->sum('total'), 2),
            'total_discount' => round((float) $invoices->sum('discount'), 2),
            'total_due' => round((float) $invoices->sum('due_amount'), 2),
            'distributors' => $distributors,
        ];
    }

    /**
     * Distributor-wise purchase register as a downloadable .xlsx workbook —
     * a flat line-item sheet (for filtering/pivoting) plus a per-distributor
     * totals sheet.
     */
    public function exportDistributorWiseExcel(Request $request)
    {
        $data = $this->buildDistributorWiseData($request);

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        $totalsSheet = $spreadsheet->createSheet();
        $totalsSheet->setTitle('By Distributor');
        $totalsSheet->fromArray(['Distributor', 'Invoices', 'Quantity', 'Total Purchases', 'Total Discount', 'Total Due'], null, 'A1');
        $totalsSheet->getStyle('A1:F1')->getFont()->setBold(true);
        $rowNumber = 2;
        foreach ($data['distributors'] as $distributor) {
            $totalsSheet->fromArray([
                $distributor['distributor_name'],
                $distributor['invoice_count'],
                $distributor['total_quantity'],
                $distributor['total_purchases'],
                $distributor['total_discount'],
                $distributor['total_due'],
            ], null, 'A'.$rowNumber);
            $rowNumber++;
        }
        foreach (range('A', 'F') as $column) {
            $totalsSheet->getColumnDimension($column)->setAutoSize(true);
        }

        $registerSheet = $spreadsheet->createSheet();
        $registerSheet->setTitle('Purchase Register');
        $headers = ['Distributor', 'Invoice #', 'Date', 'Product', 'SKU', 'Qty', 'Unit Cost', 'Discount', 'Line Total', 'Invoice Due'];
        $registerSheet->fromArray($headers, null, 'A1');
        $registerSheet->getStyle('A1:'.$registerSheet->getHighestColumn().'1')->getFont()->setBold(true);

        $rowNumber = 2;
        foreach ($data['distributors'] as $distributor) {
            foreach ($distributor['invoices'] as $invoice) {
                foreach ($invoice['items'] as $item) {
                    $registerSheet->fromArray([
                        $distributor['distributor_name'],
                        $invoice['invoice_number'],
                        $invoice['purchase_date'],
                        $item['display_name'],
                        $item['sku'],
                        $item['quantity'],
                        $item['unit_cost'],
                        $item['discount'],
                        $item['line_total'],
                        $invoice['due_amount'],
                    ], null, 'A'.$rowNumber);
                    $rowNumber++;
                }
            }
        }
        foreach (range('A', $registerSheet->getHighestColumn()) as $column) {
            $registerSheet->getColumnDimension($column)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $filename = sprintf('purchases-by-distributor_%s_to_%s.xlsx', $data['from'], $data['to']);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Distributor-wise purchase register as a downloadable PDF.
     */
    public function exportDistributorWisePdf(Request $request)
    {
        $data = $this->buildDistributorWiseData($request);

        $pdf = Pdf::loadView('reports.purchases-distributor-wise-pdf', ['data' => $data]);

        $filename = sprintf('purchases-by-distributor_%s_to_%s.pdf', $data['from'], $data['to']);

        return $pdf->download($filename);
    }

    public function priceHistory(Request $request)
    {
        $this->requireAdvancedReports();

        $companyId = $request->user()->company_id;

        $request->validate(['sku_id' => ['required', 'integer', Rule::exists('product_variant_colors', 'id')->where('company_id', $companyId)]]);

        // Ordered oldest-to-newest batch creation (id order), the same
        // ordering FIFO consumption relies on — see InventoryService.
        $batches = PurchaseItem::where('product_variant_color_id', $request->integer('sku_id'))
            ->with('purchaseInvoice.distributor')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PurchaseItem $item) => [
                'purchase_item_id' => $item->id,
                'date' => $item->purchaseInvoice->purchase_date->toDateString(),
                'invoice_number' => $item->purchaseInvoice->invoice_number,
                'distributor_name' => $item->purchaseInvoice->distributor->name,
                'quantity' => $item->quantity,
                'unit_cost' => (float) $item->unit_cost,
                'discount' => (float) $item->discount,
                'remaining_quantity' => $item->remaining_quantity,
            ]);

        return response()->json(['data' => $batches]);
    }

    /**
     * Exact per-unit wholesale cost history is the one purchase report still
     * gated by spec §8's feature-flag mechanism (Basic can't see it, Premium
     * can). The purchase summary/totals report is not gated this way — it's
     * available on every plan, same as the sales summary report.
     */
    private function requireAdvancedReports(): void
    {
        if (! SubscriptionFeatureGate::has('advanced_reports')) {
            abort(403, 'Upgrade your plan to access cost/purchase reports.');
        }
    }
}
