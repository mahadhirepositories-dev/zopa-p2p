<?php

namespace App\Http\Controllers\Master;

use App\Exports\GenericExport;
use App\Exports\RateCardTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\RateCardsImport;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\RateCard;
use App\Traits\AuthorizesRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Per-organisation vendor terms for products (unit, MOQ, MRP, net rate, lead time).
 * Every create, change and delete is written to activity_logs (entity_type RATE_CARD)
 * in the same transaction.
 */
class RateCardController extends Controller
{
    use AuthorizesRoles;

    private const TERM_RULES = [
        'uom'            => 'nullable|string|max:20',
        'moq'            => 'nullable|numeric|gt:0|max:999999999999',
        'mrp'            => 'nullable|numeric|gt:0|max:9999999999999',
        'net_rate'       => 'required|numeric|gt:0|max:9999999999999',
        'lead_time_days' => 'nullable|integer|min:0|max:3650',
    ];

    public function index(Request $request): JsonResponse
    {
        // The PO form reads the vendor's rates, so PO writers may list them too.
        abort_unless(
            $this->can('rate_cards', 'view') || $this->can('purchase_orders', 'create') || $this->can('purchase_orders', 'edit'),
            403, 'Your role does not permit this action (view on rate_cards).'
        );

        $query = RateCard::where('tenant_id', app('currentTenant')->id)
            ->with(['vendor:id,name,global_vendor_code,entity_code', 'product:id,code,entity_code,name,unit,net_rate,gst_rate', 'updater:id,name']);

        foreach (['vendor_id', 'product_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->integer($filter));
            }
        }

        return response()->json($query->latest('updated_at')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission('rate_cards', 'create');
        $tenantId = app('currentTenant')->id;

        $data = $request->validate([
            'vendor_id'  => ['required', 'integer', Rule::exists('vendors', 'id')->where('tenant_id', $tenantId)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId),
                Rule::unique('rate_cards')->where('tenant_id', $tenantId)->where('vendor_id', $request->integer('vendor_id'))],
            ...self::TERM_RULES,
        ], [
            'product_id.unique' => 'This vendor already has a rate card for this product. Edit that one instead.',
        ]);
        $product = Product::findOrFail($data['product_id']);
        $this->assertWithinMrp($product, $data);
        // UOM is locked to the Product Master unit and cannot be overridden on rate cards.
        $data['uom'] = $product->unit ?: 'Nos';

        $card = DB::transaction(function () use ($data, $tenantId) {
            $card = RateCard::create([...$data, 'tenant_id' => $tenantId, 'updated_by' => auth()->id()]);
            $this->logChange($card, 'created', $this->diff([], $card));
            return $card;
        });

        return response()->json($card->load(['vendor:id,name', 'product:id,code,entity_code,name,unit', 'updater:id,name']), 201);
    }

    public function update(Request $request, RateCard $rateCard): JsonResponse
    {
        $this->requirePermission('rate_cards', 'edit');
        $this->authorizeRateCard($rateCard);

        $data = $request->validate(self::TERM_RULES);
        $rateCard->loadMissing('product');
        $this->assertWithinMrp($rateCard->product, $data);
        $data['uom'] = $rateCard->product?->unit ?: ($rateCard->uom ?: 'Nos');

        DB::transaction(function () use ($rateCard, $data) {
            $before = $rateCard->only(RateCard::TERMS);
            $rateCard->fill($data);
            if ($rateCard->isDirty(RateCard::TERMS)) {
                $changes = $this->diff($before, $rateCard, onlyDirty: true);
                $rateCard->fill(['updated_by' => auth()->id()])->save();
                $this->logChange($rateCard, 'updated', $changes);
            }
        });

        return response()->json($rateCard->fresh(['vendor:id,name', 'product:id,code,entity_code,name,unit', 'updater:id,name']));
    }

    /**
     * Product-first batch create / price-revision across multiple unique vendors.
     */
    public function batchUpsert(Request $request): JsonResponse
    {
        abort_unless(
            $this->can('rate_cards', 'create') || $this->can('rate_cards', 'edit'),
            403, 'Your role does not permit managing rate cards.'
        );

        $tenantId = app('currentTenant')->id;
        $data = $request->validate([
            'product_id'            => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'rows'                  => 'required|array|min:1',
            'rows.*.vendor_id'      => ['required', 'integer', 'distinct', Rule::exists('vendors', 'id')->where('tenant_id', $tenantId)],
            'rows.*.moq'            => 'nullable|numeric|gt:0|max:999999999999',
            'rows.*.mrp'            => 'nullable|numeric|gt:0|max:9999999999999',
            'rows.*.net_rate'       => 'required|numeric|gt:0|max:9999999999999',
            'rows.*.lead_time_days' => 'nullable|integer|min:0|max:3650',
        ], [
            'rows.*.vendor_id.distinct' => 'Each vendor can appear only once for a product.',
        ]);

        $product = Product::findOrFail($data['product_id']);
        $lockedUom = $product->unit ?: 'Nos';

        foreach ($data['rows'] as $i => $row) {
            if (!empty($row['mrp'])) {
                $gross = round((float) $row['net_rate'] * (1 + (float) $product->gst_rate / 100), 2);
                if ($gross > round((float) $row['mrp'], 2)) {
                    throw ValidationException::withMessages(["rows.{$i}.mrp" => sprintf(
                        'Row %d: gross price %s exceeds MRP %s.',
                        $i + 1,
                        number_format($gross, 2),
                        number_format((float) $row['mrp'], 2)
                    )]);
                }
            }
        }

        $created = 0;
        $updated = 0;
        $savedCards = [];

        DB::transaction(function () use ($data, $tenantId, $product, $lockedUom, &$created, &$updated, &$savedCards) {
            foreach ($data['rows'] as $row) {
                $existing = RateCard::where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->where('vendor_id', $row['vendor_id'])
                    ->first();

                $terms = [
                    'uom'            => $lockedUom,
                    'moq'            => isset($row['moq']) && $row['moq'] !== '' ? (float) $row['moq'] : null,
                    'mrp'            => isset($row['mrp']) && $row['mrp'] !== '' ? (float) $row['mrp'] : null,
                    'net_rate'       => (float) $row['net_rate'],
                    'lead_time_days' => isset($row['lead_time_days']) && $row['lead_time_days'] !== '' ? (int) $row['lead_time_days'] : null,
                ];

                if ($existing) {
                    $this->requirePermission('rate_cards', 'edit');
                    $before = $existing->only(RateCard::TERMS);
                    $existing->fill($terms);
                    if ($existing->isDirty(RateCard::TERMS)) {
                        $changes = $this->diff($before, $existing, onlyDirty: true);
                        $existing->fill(['updated_by' => auth()->id()])->save();
                        $this->logChange($existing, 'updated', $changes);
                        $updated++;
                    }
                    $savedCards[] = $existing;
                } else {
                    $this->requirePermission('rate_cards', 'create');
                    $card = RateCard::create([
                        ...$terms,
                        'tenant_id'  => $tenantId,
                        'vendor_id'  => (int) $row['vendor_id'],
                        'product_id' => $product->id,
                        'updated_by' => auth()->id(),
                    ]);
                    $this->logChange($card, 'created', $this->diff([], $card));
                    $created++;
                    $savedCards[] = $card;
                }
            }
        });

        return response()->json([
            'created' => $created,
            'updated' => $updated,
            'message' => "Saved rate cards ({$created} added, {$updated} revised).",
            'cards'   => collect($savedCards)->map->fresh(['vendor:id,name,global_vendor_code', 'product:id,code,entity_code,name,unit,gst_rate', 'updater:id,name']),
        ]);
    }

    public function export(): BinaryFileResponse
    {
        $this->requirePermission('rate_cards', 'view');
        $tenantId = app('currentTenant')->id;

        $data = RateCard::where('tenant_id', $tenantId)
            ->with(['vendor:id,name,global_vendor_code', 'product:id,code,name,unit,gst_rate'])
            ->latest('updated_at')
            ->get()
            ->map(function ($c) {
                $gst = (float) ($c->product?->gst_rate ?? 0);
                $gross = round((float) $c->net_rate * (1 + $gst / 100), 2);
                return [
                    'Product Code'      => $c->product?->code ?? '',
                    'Product Name'      => $c->product?->name ?? '',
                    'Vendor Code'       => $c->vendor?->global_vendor_code ?? '',
                    'Vendor Name'       => $c->vendor?->name ?? '',
                    'UOM'               => $c->uom ?? $c->product?->unit ?? '',
                    'MOQ'               => $c->moq !== null ? (float) $c->moq : '',
                    'MRP'               => $c->mrp !== null ? (float) $c->mrp : '',
                    'Net Price'         => (float) $c->net_rate,
                    'Gross Price'       => $gross,
                    'Lead Time (Days)'  => $c->lead_time_days !== null ? (int) $c->lead_time_days : '',
                ];
            });

        return Excel::download(
            new GenericExport($data, ['Product Code', 'Product Name', 'Vendor Code', 'Vendor Name', 'UOM', 'MOQ', 'MRP', 'Net Price', 'Gross Price', 'Lead Time (Days)']),
            'rate-cards.xlsx'
        );
    }

    public function template(): BinaryFileResponse
    {
        $this->requirePermission('rate_cards', 'view');
        return Excel::download(
            new RateCardTemplateExport(app('currentTenant')->id),
            'rate-card-import-template.xlsx'
        );
    }

    public function import(Request $request): JsonResponse
    {
        abort_unless(
            $this->can('rate_cards', 'create') || $this->can('rate_cards', 'edit'),
            403, 'Your role does not permit importing rate cards.'
        );
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:5120']);

        $import = new RateCardsImport(app('currentTenant')->id);
        Excel::import($import, $request->file('file'));

        return response()->json([
            'created'   => $import->created,
            'updated'   => $import->updated,
            'unchanged' => $import->unchanged,
            'skipped'   => count($import->errors),
            'errors'    => $import->errors,
            'message'   => "Imported {$import->created} new, {$import->updated} revised rate card(s)."
                . (count($import->errors) ? ' ' . count($import->errors) . ' row(s) skipped — see details.' : ''),
        ]);
    }

    public function destroy(RateCard $rateCard): JsonResponse
    {
        $this->requirePermission('rate_cards', 'delete');
        $this->authorizeRateCard($rateCard);

        DB::transaction(function () use ($rateCard) {
            $changes = [];
            foreach (RateCard::TERMS as $field) {
                if ($rateCard->$field !== null) {
                    $changes[$field] = ['old' => self::logValue($field, $rateCard->$field), 'new' => null];
                }
            }
            $this->logChange($rateCard, 'deleted', $changes);
            $rateCard->delete();
        });

        return response()->json(null, 204);
    }

    /** The change log, newest first; filter by vendor_id and/or product_id. */
    public function log(Request $request): JsonResponse
    {
        $this->requirePermission('rate_cards', 'view');

        $query = ActivityLog::with('user:id,name')
            ->where('tenant_id', app('currentTenant')->id)
            ->where('entity_type', 'RATE_CARD');

        foreach (['vendor_id', 'product_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where("meta->{$filter}", $request->integer($filter));
            }
        }

        $perPage = min(max($request->integer('per_page', 50), 1), 200);
        return response()->json($query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage));
    }

    private function authorizeRateCard(RateCard $rateCard): void
    {
        abort_if($rateCard->tenant_id !== app('currentTenant')->id, 403);
    }

    /** Gross price (net plus the item master's GST) may not exceed the card's MRP. */
    private function assertWithinMrp(Product $product, array $data): void
    {
        if (empty($data['mrp'])) {
            return;
        }
        $gross = round((float) $data['net_rate'] * (1 + (float) $product->gst_rate / 100), 2);
        if ($gross > round((float) $data['mrp'], 2)) {
            throw ValidationException::withMessages(['mrp' => sprintf(
                'The gross price %s (net %s + %s%% GST from the item master) is above the MRP %s.',
                number_format($gross, 2),
                number_format((float) $data['net_rate'], 2),
                0 + (float) $product->gst_rate,
                number_format((float) $data['mrp'], 2),
            )]);
        }
    }

    public static function computeDiff(array $before, RateCard $card, bool $onlyDirty = false): array
    {
        $changes = [];
        foreach (RateCard::TERMS as $field) {
            if ($onlyDirty ? $card->isDirty($field) : $card->$field !== null) {
                $changes[$field] = [
                    'old' => self::logValue($field, $before[$field] ?? null),
                    'new' => self::logValue($field, $card->$field),
                ];
            }
        }
        return $changes;
    }

    /** Old and new value of each term that changed (or, for a new card, is set). */
    private function diff(array $before, RateCard $card, bool $onlyDirty = false): array
    {
        return self::computeDiff($before, $card, $onlyDirty);
    }

    private static function logValue(string $field, $value): string|int|float|null
    {
        return match (true) {
            $value === null             => null,
            $field === 'uom'            => (string) $value,
            $field === 'lead_time_days' => (int) $value,
            default                     => (float) $value,
        };
    }

    public static function recordChangeLog(RateCard $card, string $action, array $changes): void
    {
        $card->loadMissing(['vendor:id,name', 'product:id,code,name']);

        ActivityLog::forceCreate([
            'created_at'  => now(),
            'tenant_id'   => $card->tenant_id,
            'entity_type' => 'RATE_CARD',
            'entity_id'   => $card->id,
            'user_id'     => auth()->id(),
            'action'      => $action,
            'meta'        => [
                'vendor_id'    => $card->vendor_id,
                'vendor'       => $card->vendor?->name,
                'product_id'   => $card->product_id,
                'product'      => $card->product?->name,
                'product_code' => $card->product?->code,
                'changes'      => $changes,
            ],
        ]);
    }

    /**
     * Written directly rather than through ActivityLogService, which swallows
     * failures: a rate card change must not save without its log entry.
     * Names are copied in so an entry stays readable after its card is deleted.
     */
    private function logChange(RateCard $card, string $action, array $changes): void
    {
        self::recordChangeLog($card, $action, $changes);
    }
}
