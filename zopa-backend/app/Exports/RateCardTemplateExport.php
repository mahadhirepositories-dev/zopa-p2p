<?php

namespace App\Exports;

use App\Models\Product;
use App\Models\Vendor;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Rate card bulk-import template:
 *  - "Rate Cards": rows mapping Product Code + Vendor Code/Name -> Net Price, MRP, MOQ, Lead Time.
 *    UOM is intentionally omitted/read-only because it always comes from the Product Master.
 *  - "Products (reference)" and "Vendors (reference)" so the uploader has exact codes.
 */
class RateCardTemplateExport implements WithMultipleSheets
{
    public function __construct(private int $tenantId) {}

    public function sheets(): array
    {
        $sampleProd = Product::where('tenant_id', $this->tenantId)->where('is_active', true)->first();
        $sampleVendor = Vendor::where('tenant_id', $this->tenantId)->where('is_active', true)->first();

        return [
            new SimpleSheet(
                'Rate Cards',
                ['Product Code', 'Product Name', 'Vendor Code', 'Vendor Name', 'Net Price', 'MRP', 'MOQ', 'Lead Time (Days)'],
                [
                    [
                        $sampleProd?->code ?? 'PRD-0001',
                        $sampleProd?->name ?? 'Sample Product',
                        $sampleVendor?->global_vendor_code ?? '',
                        $sampleVendor?->name ?? 'Sample Vendor',
                        100.00,
                        150.00,
                        1,
                        7,
                    ],
                ],
            ),
            new SimpleSheet(
                'Products (reference)',
                ['Product Code', 'Client Product Code', 'Product Name', 'UOM (Product Master)', 'GST %', 'Master Net Rate'],
                $this->productRows(),
            ),
            new SimpleSheet(
                'Vendors (reference)',
                ['Global Vendor Code', 'Entity Code', 'Vendor Name'],
                $this->vendorRows(),
            ),
        ];
    }

    private function productRows(): array
    {
        $rows = Product::where('tenant_id', $this->tenantId)
            ->orderBy('code')
            ->get()
            ->map(fn ($p) => [$p->code ?? '—', $p->entity_code ?? '', $p->name, $p->unit, (float) $p->gst_rate, (float) $p->net_rate])
            ->all();

        return $rows ?: [['(No products yet)', '', '', '', '', '']];
    }

    private function vendorRows(): array
    {
        $rows = Vendor::where('tenant_id', $this->tenantId)
            ->orderBy('name')
            ->get()
            ->map(fn ($v) => [$v->global_vendor_code ?? '', $v->entity_code ?? '', $v->name])
            ->all();

        return $rows ?: [['(No vendors yet)', '', '']];
    }
}
