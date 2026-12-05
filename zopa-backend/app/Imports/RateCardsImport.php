<?php

namespace App\Imports;

use App\Http\Controllers\Master\RateCardController;
use App\Models\Product;
use App\Models\RateCard;
use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Bulk-imports / revises vendor rate cards from Excel.
 * Matches product by code (or name) and vendor by global_vendor_code / entity_code / name.
 * UOM is always locked to the Product Master's unit.
 * Every created or revised rate card writes a RATE_CARD entry to activity_logs.
 */
class RateCardsImport implements ToCollection, WithHeadingRow
{
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    /** @var array<int,string> */
    public array $errors = [];

    private array $productsByCode = [];
    private array $productsByEntityCode = [];
    private array $productsByName = [];
    private array $vendorsByGlobalCode = [];
    private array $vendorsByEntityCode = [];
    private array $vendorsByName = [];
    private array $seenPairs = [];

    public function __construct(private int $tenantId)
    {
        foreach (Product::where('tenant_id', $tenantId)->get() as $p) {
            if ($p->code) {
                $this->productsByCode[mb_strtolower(trim($p->code))] = $p;
            }
            if ($p->entity_code) {
                $this->productsByEntityCode[mb_strtolower(trim($p->entity_code))] = $p;
            }
            if ($p->name) {
                $this->productsByName[mb_strtolower(trim($p->name))] = $p;
            }
        }

        foreach (Vendor::where('tenant_id', $tenantId)->get() as $v) {
            if ($v->global_vendor_code) {
                $this->vendorsByGlobalCode[mb_strtolower(trim($v->global_vendor_code))] = $v;
            }
            if ($v->entity_code) {
                $this->vendorsByEntityCode[mb_strtolower(trim($v->entity_code))] = $v;
            }
            if ($v->name) {
                $this->vendorsByName[mb_strtolower(trim($v->name))] = $v;
            }
        }
    }

    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            $line = $index + 2;

            $prodCode = trim((string) ($row['product_code'] ?? $row['global_product_code'] ?? $row['code'] ?? ''));
            $prodName = trim((string) ($row['product_name'] ?? $row['product'] ?? ''));
            $vendCode = trim((string) ($row['vendor_code'] ?? $row['global_vendor_code'] ?? $row['vendor_global_code'] ?? ''));
            $vendName = trim((string) ($row['vendor_name'] ?? $row['vendor'] ?? ''));
            $netRateRaw = $row['net_price'] ?? $row['net_rate'] ?? null;

            if ($prodCode === '' && $prodName === '' && $vendCode === '' && $vendName === '' && ($netRateRaw === null || trim((string) $netRateRaw) === '')) {
                continue;
            }

            $rowErrors = [];

            $product = null;
            if ($prodCode !== '') {
                $k = mb_strtolower($prodCode);
                $product = $this->productsByCode[$k] ?? $this->productsByEntityCode[$k] ?? null;
            }
            if (!$product && $prodName !== '') {
                $product = $this->productsByName[mb_strtolower($prodName)] ?? null;
            }
            if (!$product) {
                $rowErrors[] = 'Product not found (check Product Code or Product Name)';
            }

            $vendor = null;
            if ($vendCode !== '') {
                $k = mb_strtolower($vendCode);
                $vendor = $this->vendorsByGlobalCode[$k] ?? $this->vendorsByEntityCode[$k] ?? null;
            }
            if (!$vendor && $vendName !== '') {
                $vendor = $this->vendorsByName[mb_strtolower($vendName)] ?? null;
            }
            if (!$vendor) {
                $rowErrors[] = 'Vendor not found (check Vendor Code or Vendor Name)';
            }

            if (!is_numeric($netRateRaw) || (float) $netRateRaw <= 0) {
                $rowErrors[] = 'Net Price must be greater than 0';
            }

            $mrpRaw = $row['mrp'] ?? null;
            $mrp = ($mrpRaw !== null && trim((string) $mrpRaw) !== '') ? $mrpRaw : null;
            if ($mrp !== null && (!is_numeric($mrp) || (float) $mrp <= 0)) {
                $rowErrors[] = 'MRP must be greater than 0 when provided';
            }

            $moqRaw = $row['moq'] ?? null;
            $moq = ($moqRaw !== null && trim((string) $moqRaw) !== '') ? $moqRaw : null;
            if ($moq !== null && (!is_numeric($moq) || (float) $moq <= 0)) {
                $rowErrors[] = 'MOQ must be greater than 0 when provided';
            }

            $leadRaw = $row['lead_time_days'] ?? $row['lead_time'] ?? null;
            $lead = ($leadRaw !== null && trim((string) $leadRaw) !== '') ? $leadRaw : null;
            if ($lead !== null && (!is_numeric($lead) || (int) $lead < 0 || (int) $lead > 3650)) {
                $rowErrors[] = 'Lead Time (Days) must be between 0 and 3650';
            }

            if ($product && $vendor) {
                $pairKey = $product->id . ':' . $vendor->id;
                if (isset($this->seenPairs[$pairKey])) {
                    $rowErrors[] = "Duplicate rate entry for {$vendor->name} / {$product->name} in import file";
                } else {
                    $this->seenPairs[$pairKey] = true;
                }
            }

            if ($product && $mrp !== null && is_numeric($netRateRaw) && (float) $netRateRaw > 0 && is_numeric($mrp)) {
                $gross = round((float) $netRateRaw * (1 + (float) $product->gst_rate / 100), 2);
                if ($gross > round((float) $mrp, 2)) {
                    $rowErrors[] = "Gross price ({$gross}) exceeds MRP ({$mrp})";
                }
            }

            if ($rowErrors) {
                $this->errors[] = "Row {$line}: " . implode('; ', $rowErrors);
                continue;
            }

            $payload = [
                'uom'            => $product->unit ?: 'Nos',
                'moq'            => $moq !== null ? (float) $moq : null,
                'mrp'            => $mrp !== null ? (float) $mrp : null,
                'net_rate'       => (float) $netRateRaw,
                'lead_time_days' => $lead !== null ? (int) $lead : null,
            ];

            DB::transaction(function () use ($product, $vendor, $payload) {
                $existing = RateCard::where('tenant_id', $this->tenantId)
                    ->where('product_id', $product->id)
                    ->where('vendor_id', $vendor->id)
                    ->first();

                if ($existing) {
                    $before = $existing->only(RateCard::TERMS);
                    $existing->fill($payload);
                    if ($existing->isDirty(RateCard::TERMS)) {
                        $changes = RateCardController::computeDiff($before, $existing, true);
                        $existing->fill(['updated_by' => auth()->id()])->save();
                        RateCardController::recordChangeLog($existing, 'updated', $changes);
                        $this->updated++;
                    } else {
                        $this->unchanged++;
                    }
                } else {
                    $card = RateCard::create([
                        ...$payload,
                        'tenant_id'  => $this->tenantId,
                        'vendor_id'  => $vendor->id,
                        'product_id' => $product->id,
                        'updated_by' => auth()->id(),
                    ]);
                    RateCardController::recordChangeLog($card, 'created', RateCardController::computeDiff([], $card));
                    $this->created++;
                }
            });
        }
    }
}
