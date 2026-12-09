<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Models\PoAttachment;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\RateCard;
use App\Services\ActivityLogService;
use App\Services\ApprovalService;
use App\Services\BudgetService;
use App\Services\GstService;
use App\Services\PoNumberService;
use App\Services\TatService;
use App\Traits\AuthorizesRoles;
use App\Services\PdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Mail\PurchaseOrderIssuedMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PurchaseOrderController extends Controller
{
    use AuthorizesRoles;
    public function __construct(
        private BudgetService      $budget,
        private GstService         $gst,
        private ApprovalService    $approval,
        private TatService         $tat,
        private ActivityLogService $actLog,
        private PoNumberService    $poNumbers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenant = app('currentTenant');

        $query = PurchaseOrder::with(['vendor', 'costCenter', 'creator'])
            ->where('tenant_id', $tenant->id);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Multi-status filter: ?statuses[]=released&statuses[]=delivered
        if ($request->has('statuses')) {
            $statuses = (array) $request->statuses;
            $query->where(function ($q) use ($statuses) {
                $q->whereIn('status', $statuses)
                  ->orWhereIn('delivery_status', $statuses);
            });
        }

        // Hide drafts from non-transact roles (like Approvers)
        if (!$this->hasTransactRole()) {
            $query->where('status', '!=', 'draft');
        }

        // grn_eligible=1 → exclude POs where every item is already fully received
        if ($request->boolean('grn_eligible')) {
            $query->whereExists(function ($sub) {
                // Keep the PO only if at least one po_item still has remaining qty
                $sub->selectRaw('1')
                    ->from('po_items')
                    ->whereColumn('po_items.po_id', 'purchase_orders.id')
                    ->whereRaw('
                        po_items.qty > COALESCE((
                            SELECT SUM(gi.accepted_qty)
                            FROM grn_items gi
                            JOIN grns g ON g.id = gi.grn_id
                            WHERE g.po_id = purchase_orders.id
                              AND gi.po_item_id = po_items.id
                        ), 0)
                    ');
            });
        }

        if ($request->has('cost_center_id')) {
            $query->where('cost_center_id', $request->cost_center_id);
        }

        $perPage = min((int) ($request->per_page ?? 500), 1000);
        return response()->json($query->latest()->paginate($perPage));
    }

    public function export(Request $request)
    {
        $tenant = app('currentTenant');
        $query = PurchaseOrder::with(['vendor', 'costCenter', 'creator', 'pr', 'prs'])
            ->where('tenant_id', $tenant->id);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->has('statuses')) {
            $query->whereIn('status', (array) $request->statuses);
        }
        if (!$this->hasTransactRole()) {
            $query->where('status', '!=', 'draft');
        }
        if ($request->has('cost_center_id')) {
            $query->where('cost_center_id', $request->cost_center_id);
        }

        $pos = $query->latest()->get();

        // No submitted_at column exists (po_date is overwritten at approval), so take the
        // latest 'submitted' activity entry per PO — latest, so a reset + resubmit shows the
        // submission that led to the current approval. One grouped query, not one per row.
        $submittedAt = \App\Models\ActivityLog::where('entity_type', 'PO')
            ->where('action', 'submitted')
            ->whereIn('entity_id', $pos->pluck('id'))
            ->groupBy('entity_id')
            ->selectRaw('entity_id, MAX(created_at) as at')
            ->pluck('at', 'entity_id');

        // Timestamps are stored in UTC; show IST dates (a UTC date is a day off late at night).
        $ist = fn($ts) => $ts ? \Carbon\Carbon::parse($ts)->timezone('Asia/Kolkata')->format('Y-m-d') : null;

        $data = $pos->map(function ($po) use ($submittedAt, $ist) {
            // A PO can be built from several PRs (po_prs pivot); fall back to the single pr_id link.
            $prs = $po->prs->isNotEmpty() ? $po->prs : collect([$po->pr])->filter();

            return [
                'PO Number' => $po->po_number ?? 'Draft',
                'Vendor' => optional($po->vendor)->name,
                'Cost Center' => optional($po->costCenter)->name,
                'Grand Total' => $po->grand_total,
                'Status' => ucfirst($po->status),
                'Created By' => optional($po->creator)->name,
                'Created At' => $po->created_at->format('Y-m-d'),
                'PR Date' => $prs->map(fn($pr) => $ist($pr->created_at))->unique()->implode(', ') ?: null,
                'PO Submission Date' => $ist($submittedAt[$po->id] ?? null),
                'Approved Date' => $ist($po->approved_at),
                'Release Date' => $ist($po->released_at),
                'Delivery Date' => $ist($po->delivered_at),
            ];
        });

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\GenericExport($data, ['PO Number', 'Vendor', 'Cost Center', 'Grand Total', 'Status', 'Created By', 'Created At', 'PR Date', 'PO Submission Date', 'Approved Date', 'Release Date', 'Delivery Date']),
            'purchase_orders.xlsx'
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission('purchase_orders', 'create');

        $request->validate([
            'vendor_id' => 'required|integer',
            'cost_center_id' => 'required|integer',
            'po_valid_till' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string',
            'items.*.qty' => 'required|numeric|min:0.001',
            'items.*.unit' => 'nullable|string|max:20',
            'items.*.net_rate' => 'required|numeric|min:0',
            'items.*.gst_rate' => 'required|numeric|min:0',
            'items.*.required_by' => 'nullable|date',
            'freight' => 'nullable|numeric|min:0',
            'freight_gst_rate' => 'nullable|numeric|min:0|max:100',
            'discount' => 'nullable|numeric|min:0',
        ]);

        $tenant = app('currentTenant');
        $user = auth()->user();

        $vendorAddress = \App\Models\VendorAddress::find($request->vendor_address_id);
        $billToLocation = \App\Models\Location::find($request->bill_to_location_id);

        $vendorStateCode = $vendorAddress?->state_code ?? '';
        $companyStateCode = $billToLocation?->state_code ?? '';

        $totals = $this->gst->calculatePoTotals(
            $request->items,
            (float) ($request->freight ?? 0),
            $vendorStateCode,
            $companyStateCode,
            (float) ($request->freight_gst_rate ?? 0),
            (float) ($request->discount ?? 0)
        );

        $costCenter = \App\Models\CostCenter::with('tenant')->find($request->cost_center_id);
        if (!$costCenter) {
            return response()->json(['error' => 'Selected cost center not found.'], 422);
        }

        $this->enforceLockedRates($request->items, $request->integer('vendor_id'), $costCenter->tenant_id ?? $tenant->id);

        // NOTE: Budget check is intentionally deferred to submit().
        // Saving as draft is always allowed even if over budget;
        // only submission is blocked when budget is insufficient.

        $po = DB::transaction(function () use ($request, $tenant, $user, $totals, $costCenter) {
            $po = PurchaseOrder::create([
                ...$request->only([
                    'pr_id', 'pr_reference', 'vendor_id', 'vendor_address_id', 'cost_center_id',
                    'bill_to_location_id',
                    'po_valid_till', 'payment_terms_json', 'warranty_months',
                    'terms_conditions',
                ]),
                'ship_to_location_id' => $request->ship_to_location_id ?: $request->bill_to_location_id,
                'tenant_id' => $costCenter?->tenant_id ?? $tenant->id,
                'freight' => $request->freight ?? 0,
                'freight_gst_rate' => $request->freight_gst_rate ?? 0,
                'created_by' => $user->id,
                'created_by_role' => app('currentRole'),
                'status' => 'draft',
                ...$totals,
            ]);

            // Track which PRs are linked so we can update conversion tracking
            $linkedPrIds = array_filter(array_unique(
                array_merge(
                    $request->filled('pr_id') ? [$request->pr_id] : [],
                    collect($request->items)->pluck('pr_id')->filter()->unique()->values()->toArray()
                )
            ));

            // Snapshot product master fields at creation so the document never
            // changes if the product is later edited (renamed / re-coded / new HSN).
            $productMap = \App\Models\Product::whereIn(
                'id', collect($request->items)->pluck('product_id')->filter()->unique()
            )->get()->keyBy('id');

            $insertItems = [];
            $prIncrements = [];
            $now = now();

            foreach ($request->items as $i => $item) {
                $grossRate = $item['net_rate'] * (1 + $item['gst_rate'] / 100);
                $product = isset($item['product_id']) ? $productMap->get($item['product_id']) : null;
                $insertItems[] = [
                    'po_id'           => $po->id,
                    'sno'             => $i + 1,
                    'pr_item_id'      => $item['pr_item_id'] ?? null,
                    'product_id'      => $item['product_id'] ?? null,
                    'product_code'    => $product?->code,
                    'product_name'    => $product?->name,
                    'hsn_code'        => $product?->hsn_code,
                    'description'     => $item['description'],
                    'category_id'     => $item['category_id'] ?? null,
                    'qty'             => $item['qty'],
                    'unit'            => $item['unit'] ?? null,
                    'net_rate'        => $item['net_rate'],
                    'gst_rate'        => $item['gst_rate'],
                    'gross_rate'      => $grossRate,
                    'amount'          => $grossRate * $item['qty'],
                    'required_by'     => $item['required_by'] ?? null,
                    'warranty_months' => $item['warranty_months'] ?? 0,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];

                if (!empty($item['pr_item_id'])) {
                    $prItemId = (int) $item['pr_item_id'];
                    $prIncrements[$prItemId] = ($prIncrements[$prItemId] ?? 0.0) + (float) $item['qty'];
                }
            }

            foreach (array_chunk($insertItems, 200) as $chunk) {
                PoItem::insert($chunk);
            }

            if (!empty($prIncrements)) {
                $prItemsToUpdate = \App\Models\PrItem::whereIn('id', array_keys($prIncrements))->get();
                foreach ($prItemsToUpdate as $prItem) {
                    $inc = $prIncrements[$prItem->id] ?? 0;
                    if ($inc > 0) {
                        $prItem->increment('converted_qty', $inc);
                    }
                }
            }

            $this->tat->stamp($po->id, 'po_created_at', now());

            // Link all PRs and update their statuses
            foreach ($linkedPrIds as $prId) {
                $pr = \App\Models\PurchaseRequisition::with('items')->find($prId);
                if (!$pr) continue;

                // Attach to po_prs pivot
                $po->prs()->syncWithoutDetaching([$prId]);

                $pr->update(['buyer_id' => auth()->id()]);
                \App\Models\PurchaseRequisition::syncPrConversion($pr);

                \App\Models\TatRecord::where('po_id', $po->id)->update([
                    'pr_id'           => $prId,
                    'pr_submitted_at' => $pr->submitted_at,
                ]);

                $this->actLog->log('PR', $prId, 'po_created', ['po_id' => $po->id, 'status' => $pr->fresh()->status]);
            }

            $this->actLog->log('PO', $po->id, 'created', ['status' => 'draft', 'amount' => (float) $po->grand_total]);

            return $po;
        });

        return response()->json($po->load('items'), 201);
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizePoAccess($purchaseOrder);
        return response()->json(
            $purchaseOrder->load([
                'items.product', 'items.prItem',
                'vendor', 'vendorAddress',
                'costCenter.department', 'costCenter.project', 'costCenter.location',
                'billToLocation', 'shipToLocation',
                'approvals.assignedTo', 'attachments',
                'invoices', 'grns',
                'pr:id,pr_number,title,status',
                'prs:id,pr_number,title,status',
            ])
        );
    }

    public function activities(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizePoAccess($purchaseOrder);
        return response()->json($this->actLog->forEntity('PO', $purchaseOrder->id));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requirePermission('purchase_orders', 'edit');
        $this->authorizePoAccess($purchaseOrder);

        if (!in_array($purchaseOrder->status, ['draft', 'returned'])) {
            return response()->json(['error' => 'Only draft or returned POs can be edited.'], 422);
        }

        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string',
            'items.*.qty' => 'required|numeric|min:0.001',
            'items.*.unit' => 'nullable|string|max:20',
            'items.*.net_rate' => 'required|numeric|min:0',
            'items.*.gst_rate' => 'required|numeric|min:0',
            'items.*.required_by' => 'nullable|date',
            'freight' => 'nullable|numeric|min:0',
            'freight_gst_rate' => 'nullable|numeric|min:0|max:100',
            'discount' => 'nullable|numeric|min:0',
        ]);

        $this->enforceLockedRates(
            $request->items,
            $request->filled('vendor_id') ? $request->integer('vendor_id') : $purchaseOrder->vendor_id,
            $purchaseOrder->tenant_id,
        );

        try {
            $po = DB::transaction(function () use ($request, $purchaseOrder) {
                // Recompute totals from the edited lines (IGST vs CGST+SGST by state)
                // — a draft edit must not keep the original stale totals.
                $vendorAddress  = \App\Models\VendorAddress::find($request->vendor_address_id);
                $billToLocation = \App\Models\Location::find($request->bill_to_location_id);
                $totals = $this->gst->calculatePoTotals(
                    $request->items,
                    (float) ($request->freight ?? 0),
                    $vendorAddress?->state_code ?? '',
                    $billToLocation?->state_code ?? '',
                    (float) ($request->freight_gst_rate ?? 0),
                    (float) ($request->discount ?? 0),
                );

                $productMap = \App\Models\Product::whereIn(
                    'id', collect($request->items)->pluck('product_id')->filter()->unique()
                )->get()->keyBy('id');

                // Track net conversion deltas per PR item (oldItem decrements, newItem increments)
                $prDeltas = [];
                foreach ($purchaseOrder->items as $oldItem) {
                    if ($oldItem->pr_item_id) {
                        $prItemId = (int) $oldItem->pr_item_id;
                        $prDeltas[$prItemId] = ($prDeltas[$prItemId] ?? 0.0) - (float) $oldItem->qty;
                    }
                }

                $purchaseOrder->items()->delete();

                $insertItems = [];
                $now = now();
                foreach ($request->items as $i => $item) {
                    $grossRate = $item['net_rate'] * (1 + $item['gst_rate'] / 100);
                    $product = isset($item['product_id']) ? $productMap->get($item['product_id']) : null;
                    $insertItems[] = [
                        'po_id'           => $purchaseOrder->id,
                        'sno'             => $i + 1,
                        'pr_item_id'      => $item['pr_item_id'] ?? null,
                        'product_id'      => $item['product_id'] ?? null,
                        'product_code'    => $product?->code,
                        'product_name'    => $product?->name,
                        'hsn_code'        => $product?->hsn_code,
                        'description'     => $item['description'],
                        'category_id'     => $item['category_id'] ?? null,
                        'qty'             => $item['qty'],
                        'unit'            => $item['unit'] ?? null,
                        'net_rate'        => $item['net_rate'],
                        'gst_rate'        => $item['gst_rate'],
                        'gross_rate'      => $grossRate,
                        'amount'          => $grossRate * $item['qty'],
                        'required_by'     => $item['required_by'] ?? null,
                        'warranty_months' => $item['warranty_months'] ?? 0,
                        'created_at'      => $now,
                        'updated_at'      => $now,
                    ];

                    if (!empty($item['pr_item_id'])) {
                        $prItemId = (int) $item['pr_item_id'];
                        $prDeltas[$prItemId] = ($prDeltas[$prItemId] ?? 0.0) + (float) $item['qty'];
                    }
                }

                foreach (array_chunk($insertItems, 200) as $chunk) {
                    PoItem::insert($chunk);
                }

                if (!empty($prDeltas)) {
                    $prItemsToUpdate = \App\Models\PrItem::whereIn('id', array_keys($prDeltas))->get();
                    foreach ($prItemsToUpdate as $prItem) {
                        $delta = $prDeltas[$prItem->id] ?? 0.0;
                        if ($delta > 0) {
                            $prItem->increment('converted_qty', $delta);
                        } elseif ($delta < 0) {
                            $dec = min((float) $prItem->converted_qty, abs($delta));
                            if ($dec > 0) {
                                $prItem->decrement('converted_qty', $dec);
                            }
                        }
                    }
                }

                // Track and sync PR links for this PO after edit
                $linkedPrIds = array_filter(array_unique(
                    array_merge(
                        $request->filled('pr_id') ? [$request->pr_id] : [],
                        collect($request->items)->pluck('pr_id')->filter()->unique()->values()->toArray()
                    )
                ));

                // Detach all PRs first, then re-sync
                $purchaseOrder->prs()->detach();
                
                foreach ($linkedPrIds as $prId) {
                    $pr = \App\Models\PurchaseRequisition::with('items')->find($prId);
                    if (!$pr) continue;

                    $purchaseOrder->prs()->syncWithoutDetaching([$prId]);
                    $pr->update(['buyer_id' => auth()->id()]);
                    \App\Models\PurchaseRequisition::syncPrConversion($pr);
                }

                // If the PO was returned, log what the buyer changed before re-saving
                if ($purchaseOrder->status === 'returned') {
                    $oldItems = $purchaseOrder->items->keyBy('sno');
                    $changes  = [];
                    foreach ($request->items as $i => $item) {
                        $sno    = $i + 1;
                        $old    = $oldItems->get($sno);
                        $oldRate = $old ? (float) $old->net_rate : null;
                        $newRate = (float) $item['net_rate'];
                        $oldQty  = $old ? (float) $old->qty : null;
                        $newQty  = (float) $item['qty'];
                        if ($old && ($oldRate !== $newRate || $oldQty !== $newQty)) {
                            $changes[] = [
                                'sno'       => $sno,
                                'desc'      => $item['description'],
                                'old_rate'  => $oldRate,
                                'new_rate'  => $newRate,
                                'old_qty'   => $oldQty,
                                'new_qty'   => $newQty,
                            ];
                        }
                    }
                    if (!empty($changes)) {
                        app(\App\Services\ActivityLogService::class)->log(
                            'PO', $purchaseOrder->id,
                            'edited_after_return',
                            ['changes' => $changes]
                        );
                    }
                }

                $purchaseOrder->update([
                    ...$request->only([
                        'pr_reference', 'vendor_id', 'vendor_address_id', 'cost_center_id',
                        'bill_to_location_id', 'po_valid_till',
                        'payment_terms_json', 'warranty_months', 'terms_conditions',
                    ]),
                    'ship_to_location_id' => $request->ship_to_location_id ?: ($request->bill_to_location_id ?: $purchaseOrder->ship_to_location_id),
                    'freight' => $request->freight ?? 0,
                    'freight_gst_rate' => $request->freight_gst_rate ?? 0,
                    'status'  => 'draft',   // returned → draft after buyer edits
                    ...$totals,
                ]);

                return $purchaseOrder->fresh('items');
            });
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'error' => 'Could not save the purchase order: ' . $e->getMessage(),
            ], 422);
        }

        return response()->json($po);
    }

    /**
     * A line with a product must use the vendor's rate card rate and unit, else the
     * product master rate when that is above zero. The PO's total quantity of a
     * product must meet the rate card's MOQ. The form shows rate and unit read-only;
     * this stops the same change being made through the API.
     */
    private function enforceLockedRates(array $items, ?int $vendorId, int $tenantId): void
    {
        $locked = RateCard::lockedTerms($tenantId, $vendorId, array_column($items, 'product_id'));
        $errors = [];
        $qtyByProduct = [];
        $firstLine = [];
        foreach ($items as $i => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $lock = $locked[$productId] ?? null;
            if (!$lock) {
                continue;
            }
            $qtyByProduct[$productId] = ($qtyByProduct[$productId] ?? 0) + (float) $item['qty'];
            $firstLine[$productId] ??= $i;

            if (abs((float) $item['net_rate'] - $lock['rate']) >= 0.005) {
                $errors["items.$i.net_rate"] = sprintf(
                    'Line %d: the rate is fixed at %s by %s.',
                    $i + 1,
                    number_format($lock['rate'], 2),
                    $lock['source'] === 'rate_card' ? "this vendor's rate card" : 'the product master',
                );
            }
            if ($lock['uom'] !== null && strcasecmp(trim((string) ($item['unit'] ?? '')), $lock['uom']) !== 0) {
                $errors["items.$i.unit"] = sprintf("Line %d: the unit is fixed at %s by this vendor's rate card.", $i + 1, $lock['uom']);
            }
        }
        foreach ($qtyByProduct as $productId => $qty) {
            $moq = $locked[$productId]['moq'];
            if ($moq !== null && $qty + 0.0005 < $moq) {
                $i = $firstLine[$productId];
                $errors["items.$i.qty"] = sprintf(
                    "Line %d: this vendor's minimum order is %s %s; this PO orders %s.",
                    $i + 1, 0 + $moq, $locked[$productId]['uom'], 0 + $qty,
                );
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function submit(PurchaseOrder $purchaseOrder): JsonResponse
    {
        try {
            $this->requireTransactRole();
            $this->authorizePoAccess($purchaseOrder);

            if ($purchaseOrder->status !== 'draft') {
                return response()->json(['error' => 'Only draft POs can be submitted.'], 422);
            }

            // Ensure valid cost center
            $cc = null;
            if ($purchaseOrder->cost_center_id) {
                $cc = CostCenter::with('tenant')->find($purchaseOrder->cost_center_id);
            }
            if (!$cc && $purchaseOrder->tenant_id) {
                $cc = CostCenter::with('tenant')->where('tenant_id', $purchaseOrder->tenant_id)->where('is_active', true)->first()
                    ?: CostCenter::with('tenant')->where('tenant_id', $purchaseOrder->tenant_id)->first();
                if ($cc) {
                    $purchaseOrder->update(['cost_center_id' => $cc->id]);
                }
            }

            if (!$cc) {
                return response()->json(['error' => 'A valid Cost Center must be selected before submitting.'], 422);
            }

            // Ensure tenant
            $tenant = $cc->tenant ?: \App\Models\Tenant::find($purchaseOrder->tenant_id ?: $cc->tenant_id);
            if (!$tenant) {
                return response()->json(['error' => 'Tenant could not be resolved for this PO.'], 422);
            }

            // Budget check is enforced here (at submit) — not at draft creation.
            $fiscalYear = $this->budget->currentFiscalYear($cc);
            $available  = $this->budget->getAvailable($cc->id, $fiscalYear);
            if ((float) $purchaseOrder->grand_total > (float) $available['available']) {
                return response()->json([
                    'error' => 'Insufficient budget. Available: ₹' . number_format($available['available'], 2)
                             . ', Required: ₹' . number_format($purchaseOrder->grand_total, 2) . '.'
                ], 422);
            }

            DB::transaction(function () use ($purchaseOrder, $cc, $tenant, $fiscalYear) {
                // Generate PO number on first submission (draft has none)
                if (!$purchaseOrder->po_number) {
                    $poNumber = $this->poNumbers->generate($tenant);
                    $purchaseOrder->update([
                        'po_number' => $poNumber,
                        'po_date'   => now()->toDateString(),
                    ]);
                }

                $this->budget->freeze(
                    $purchaseOrder->cost_center_id ?: $cc->id,
                    $fiscalYear,
                    $purchaseOrder->grand_total,
                    'PO',
                    $purchaseOrder->id,
                    auth()->id() ?? ($purchaseOrder->created_by ?: 1),
                    "Budget frozen for PO submission"
                );

                $this->approval->routeForApproval($purchaseOrder);
                $this->actLog->log('PO', $purchaseOrder->id, 'submitted');
            });

            return response()->json($purchaseOrder->fresh());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('PO Submit failed for PO #' . $purchaseOrder->id . ': ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return response()->json(['error' => 'Submission failed: ' . $e->getMessage()], 422);
        }
    }

    public function release(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireTransactRole();
        $this->authorizePoAccess($purchaseOrder);

        if ($purchaseOrder->status !== 'approved') {
            return response()->json(['error' => 'Only approved POs can be released.'], 422);
        }

        $purchaseOrder->update([
            'status' => 'released',
            'released_at' => now(),
        ]);

        $this->tat->stamp($purchaseOrder->id, 'po_released_at', now());
        $this->actLog->log('PO', $purchaseOrder->id, 'released');

        // Parse optional CC emails
        $ccEmails = [];
        if ($request->filled('cc_emails')) {
            $rawCc = is_array($request->cc_emails) ? $request->cc_emails : explode(',', $request->cc_emails);
            $ccEmails = array_values(array_filter(array_map('trim', $rawCc), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        }

        // Issue the PO to the vendor by email (PO PDF attached). Non-fatal:
        // a missing vendor email or any mail error never blocks the release.
        $emailed = $this->emailPoToVendor($purchaseOrder, $ccEmails);
        if ($emailed) {
            $this->actLog->log('PO', $purchaseOrder->id, 'emailed_to_vendor', [
                'email' => optional($purchaseOrder->vendor)->email,
                'cc'    => $ccEmails,
            ]);
        }

        $fresh = $purchaseOrder->fresh();
        $fresh->setAttribute('emailed_to_vendor', $emailed);
        return response()->json($fresh);
    }

    /**
     * Manually (re-)send the PO to the vendor by email — used by the
     * "Send to Vendor" button, e.g. after adding the vendor's email address
     * or to re-issue the document.
     */
    public function sendToVendor(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireTransactRole();
        $this->authorizePoAccess($purchaseOrder);

        if (!in_array($purchaseOrder->status, ['approved', 'released', 'partially_delivered', 'delivered', 'invoiced', 'payment_released'])) {
            return response()->json(['error' => 'Only approved or issued POs can be emailed to the vendor.'], 422);
        }

        $purchaseOrder->loadMissing('vendor');
        if (!optional($purchaseOrder->vendor)->email) {
            return response()->json(['error' => 'This vendor has no email address on file. Add one on the vendor record first.'], 422);
        }

        $ccEmails = [];
        if ($request->filled('cc_emails')) {
            $rawCc = is_array($request->cc_emails) ? $request->cc_emails : explode(',', $request->cc_emails);
            $ccEmails = array_values(array_filter(array_map('trim', $rawCc), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        }

        if (!$this->emailPoToVendor($purchaseOrder, $ccEmails)) {
            return response()->json(['error' => 'Could not send the email. Please try again.'], 500);
        }

        $this->actLog->log('PO', $purchaseOrder->id, 'emailed_to_vendor', [
            'email' => $purchaseOrder->vendor->email,
            'cc'    => $ccEmails,
        ]);

        return response()->json(['message' => "Purchase order emailed to {$purchaseOrder->vendor->email}."]);
    }

    /**
     * Queue the PO-issued email to the vendor. Returns false (without throwing)
     * when the vendor has no email or the mail layer errors, so callers in the
     * release flow are never blocked by mail problems.
     */
    private function emailPoToVendor(PurchaseOrder $po, array $ccEmails = []): bool
    {
        $po->loadMissing([
            'items.product', 'vendor', 'vendorAddress', 'costCenter', 'tenant',
            'billToLocation', 'shipToLocation',
        ]);

        $email = optional($po->vendor)->email;
        if (!$email) {
            return false;
        }

        try {
            \Illuminate\Support\Facades\Mail::to($email)->queue(new \App\Mail\PurchaseOrderIssuedMail($po, $ccEmails));
        } catch (\Throwable $e) {
            report($e);
            return false;
        }

        return true;
    }

    public function deliver(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return $this->markDeliveryStatus(new Request(['status' => 'delivered']), $purchaseOrder);
    }

    /**
     * Update delivery status (partially_delivered or delivered) and send nudge notification to GRN handlers.
     */
    public function markDeliveryStatus(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireTransactRole();
        $this->authorizePoAccess($purchaseOrder);

        $request->validate([
            'status' => 'required|in:partially_delivered,delivered',
            'notes'  => 'nullable|string|max:1000',
        ]);

        if (!in_array($purchaseOrder->status, ['released', 'partially_delivered', 'delivered'])) {
            return response()->json(['error' => 'Delivery status can only be set for released POs.'], 422);
        }

        $updateData = [
            'delivery_status' => $request->status,
            'delivery_notes'  => $request->notes ?? null,
        ];

        if ($request->status === 'delivered') {
            $updateData['status']       = 'delivered';
            $updateData['delivered_at'] = now();
            $this->tat->stamp($purchaseOrder->id, 'po_delivered_at', now());
        }

        $purchaseOrder->update($updateData);

        $this->actLog->log('PO', $purchaseOrder->id, 'delivery_status_updated', [
            'delivery_status' => $request->status,
            'remarks'         => $request->notes ?? ($request->status === 'partially_delivered' ? 'Partially Delivered' : 'Fully Delivered'),
            'notes'           => $request->notes ?? null,
        ]);


        // Nudge GRN handlers / store managers by emailing users with transaction access in the tenant
        try {
            $tenant = app('currentTenant');
            $tenantUsers = \App\Models\UserTenantRole::where('tenant_id', $tenant->id)
                ->with('user')
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id');

            foreach ($tenantUsers as $u) {
                if (!empty($u->email)) {
                    \Illuminate\Support\Facades\Mail::to($u->email)->queue(
                        new \App\Mail\GrnNudgeMail($purchaseOrder, $request->status, $request->notes ?? null)
                    );
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json($purchaseOrder->fresh([
            'items.product', 'vendor', 'vendorAddress',
            'costCenter.department', 'costCenter.project', 'costCenter.location',
            'approvals.assignedTo', 'billToLocation', 'shipToLocation',
            'tenant', 'creator', 'approver', 'attachments'
        ]));
    }

    /**
     * Super-admin tool: reset a non-draft PO back to draft, reversing all
     * lifecycle side effects (budget freeze, GRNs, invoices, approvals, TAT)
     * so the approval workflow can be re-run after (re)configuring approvers.
     */
    public function resetToDraft(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireRole('zopa_super_admin');
        $this->authorizePoAccess($purchaseOrder);

        if ($purchaseOrder->status === 'draft') {
            return response()->json(['error' => 'This PO is already a draft.'], 422);
        }

        app(\App\Services\PoResetService::class)->resetToDraft($purchaseOrder);

        return response()->json($purchaseOrder->fresh('items'));
    }

    /**
     * Super-admin diagnostic: shows which approval configs exist for a PO's cost center,
     * so we can understand why a PO auto-approved or got routed unexpectedly.
     */
    public function approvalDiagnostic(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireRole('zopa_super_admin');
        $this->authorizePoAccess($purchaseOrder);

        $po = $purchaseOrder->load('costCenter');

        // Every config on this PO's cost center (all types), with resolved approver IDs.
        $configs = \App\Models\ApprovalConfig::where('cost_center_id', $po->cost_center_id)
            ->orderBy('type')->orderBy('level')->get()
            ->map(fn ($c) => [
                'id'                 => $c->id,
                'type'               => $c->type,
                'level'              => $c->level,
                'is_active'          => $c->is_active,
                'amount_limit'       => $c->amount_limit,
                'user_id'            => $c->user_id,
                'user_ids'           => $c->user_ids,
                'resolved_user_ids'  => $c->resolved_user_ids,
            ]);

        // The exact set requiredPoConfigs() would return for this PO's amount.
        $poConfigs = \App\Models\ApprovalConfig::where('cost_center_id', $po->cost_center_id)
            ->where('type', 'po')->where('is_active', true)->orderBy('level')->get();
        $required = collect();
        foreach ($poConfigs as $c) {
            $required->push('L' . $c->level);
            if (is_null($c->amount_limit) || (float) $po->grand_total <= (float) $c->amount_limit) break;
        }

        // Actual approval records currently on this PO.
        $approvals = \App\Models\Approval::where('entity_type', 'PO')
            ->where('entity_id', $po->id)
            ->with('assignedTo:id,name,email')
            ->orderBy('level')->orderBy('id')
            ->get(['id', 'level', 'assigned_to_user_id', 'action', 'acted_at', 'created_at']);

        $poConfigCount = $poConfigs->count();
        $verdict = $poConfigCount === 0
            ? '❌ NO active PO approval config on this cost center → routeForApproval auto-approves. '
              . 'The L1 approver you set was NOT saved against THIS cost center + type=po.'
            : '✅ ' . $poConfigCount . ' active PO config(s) found → this PO SHOULD route to '
              . $required->implode(' → ') . ', not auto-approve.';

        return response()->json([
            'po_id'            => $po->id,
            'po_number'        => $po->po_number,
            'po_status'        => $po->status,
            'cost_center_id'   => $po->cost_center_id,
            'cost_center_name' => $po->costCenter?->name,
            'grand_total'      => $po->grand_total,
            'VERDICT'          => $verdict,
            'would_route_to'   => $required->values(),
            'configs_for_this_cost_center' => $configs,
            'approval_records_on_this_po'  => $approvals,
        ]);
    }

    public function releasePayment(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireAdminRole();   // financial action — admin only
        $this->authorizePoAccess($purchaseOrder);

        if ($purchaseOrder->status !== 'invoiced') {
            return response()->json(['error' => 'Only invoiced POs can have payment released.'], 422);
        }

        $purchaseOrder->update([
            'status'               => 'payment_released',
            'payment_released_at'  => now(),
        ]);

        $this->actLog->log('PO', $purchaseOrder->id, 'payment_released');

        return response()->json($purchaseOrder->fresh());
    }

    public function upload(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireTransactRole();
        $this->authorizePoAccess($purchaseOrder);

        $uploadedFiles = [];
        if ($request->hasFile('file')) {
            $uploadedFiles[] = $request->file('file');
        } elseif ($request->hasFile('files')) {
            $files = $request->file('files');
            $uploadedFiles = is_array($files) ? $files : [$files];
        }

        if (empty($uploadedFiles)) {
            return response()->json(['message' => 'No files were uploaded.'], 422);
        }

        $createdAttachments = [];
        foreach ($uploadedFiles as $file) {
            if (!$file->isValid()) {
                continue;
            }
            if ($file->getSize() > 10240 * 1024) {
                return response()->json(['message' => "File {$file->getClientOriginalName()} exceeds maximum size limit of 10MB."], 422);
            }

            $path = $file->store("po-attachments/{$purchaseOrder->id}", 'local');

            $createdAttachments[] = PoAttachment::create([
                'po_id'         => $purchaseOrder->id,
                'name'          => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                'original_name' => $file->getClientOriginalName(),
                'file_path'     => $path,
                'size'          => $file->getSize(),
                'uploaded_by'   => auth()->id(),
            ]);
        }

        return response()->json($createdAttachments, 201);
    }

    public function pdf(PurchaseOrder $purchaseOrder): Response
    {
        $this->authorizePoAccess($purchaseOrder);
        try {
            $po = $purchaseOrder->load(['items.product', 'vendor', 'vendorAddress', 'costCenter.department', 'costCenter.project', 'costCenter.location', 'approvals.assignedTo', 'billToLocation', 'shipToLocation', 'tenant', 'creator', 'approver']);

            $bytes  = PdfService::makePoPdf($po);
            $safeNo = str_replace(['/', '\\'], '-', (string) ($po->po_number ?: $po->id));

            return response($bytes, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="PO-' . $safeNo . '.pdf"',
                'X-Pdf-Engine'        => PdfService::$lastEngineUsed,
            ]);
        } catch (\Throwable $e) {
            \Log::error("[PurchaseOrderController@pdf] Failed to generate PDF for PO {$purchaseOrder->id}: " . $e->getMessage(), [
                'exception' => $e,
            ]);
            return response("Error generating PDF: " . $e->getMessage(), 500, [
                'Content-Type' => 'text/plain',
            ]);
        }
    }

    /**
     * Issue a short-lived single-use token URL for unauthenticated PDF download.
     * This solves the browser file-download Authorization-header problem.
     */
    public function pdfUrl(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizePoAccess($purchaseOrder);

        $token = bin2hex(random_bytes(32));
        \Cache::put("pdf_dl_{$token}", [
            'po_id'     => $purchaseOrder->id,
            'tenant_id' => $purchaseOrder->tenant_id,
        ], now()->addMinutes(10));

        return response()->json([
            'url' => url("/api/po-pdf/{$purchaseOrder->id}") . '?token=' . $token,
        ]);
    }

    /**
     * Unauthenticated PDF download using a one-time cache token.
     * Route uses a plain integer {id} — NO route-model binding — so no middleware
     * or Eloquent global-scope can fire before we validate the token.
     */
    public function pdfByToken(int $id, \Illuminate\Http\Request $request): Response
    {
        $token = (string) $request->query('token', '');
        $data  = \Cache::get("pdf_dl_{$token}");

        abort_if(!$data, 403, 'Invalid or expired download link.');
        abort_if((int) $data['po_id'] !== $id, 403, 'Token / PO mismatch.');

        // Lookup the PO manually — after token is validated
        $purchaseOrder = PurchaseOrder::find($id);
        abort_if(!$purchaseOrder, 404, 'Purchase order not found.');
        abort_if((int) $data['tenant_id'] !== $purchaseOrder->tenant_id, 403, 'Tenant mismatch.');

        try {
            $po = $purchaseOrder->load([
                'items.product', 'vendor', 'vendorAddress',
                'costCenter.department', 'costCenter.project', 'costCenter.location',
                'approvals.assignedTo', 'billToLocation', 'shipToLocation', 'tenant',
                'creator', 'approver',
            ]);

            $bytes  = PdfService::makePoPdf($po);
            $safeNo = str_replace(['/', '\\'], '-', (string) ($po->po_number ?: $po->id));

            return response($bytes, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="PO-' . $safeNo . '.pdf"',
                'X-Pdf-Engine'        => PdfService::$lastEngineUsed,
            ]);
        } catch (\Throwable $e) {
            \Log::error("[PurchaseOrderController@pdfByToken] Failed to generate PDF for PO {$id}: " . $e->getMessage(), [
                'exception' => $e,
            ]);
            return response("Error generating PDF: " . $e->getMessage(), 500, [
                'Content-Type' => 'text/plain',
            ]);
        }
    }

    private function authorizePoAccess(PurchaseOrder $po): void

    {
        $tenant = app('currentTenant');
        abort_if($po->tenant_id !== $tenant->id, 403);
    }
}
