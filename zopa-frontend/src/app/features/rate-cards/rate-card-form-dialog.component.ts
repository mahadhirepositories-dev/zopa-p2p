import { Component, inject, signal, computed, OnInit } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { DecimalPipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MAT_DIALOG_DATA, MatDialog, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { environment } from '../../../environments/environment';
import { NotificationService } from '../../core/services/notification.service';
import { SearchSelectDialogComponent, SearchSelectOption } from '../../shared/components/search-select-dialog.component';
import { RateCard, grossPrice } from './rate-card-list.component';

interface Named {
  id: number;
  name: string;
  code?: string;
  entity_code?: string | null;
  global_vendor_code?: string;
  net_rate?: number | string;
  gst_rate?: number | string;
  unit?: string;
  is_active?: boolean;
}

interface VendorRateRow {
  vendor_id: number | null;
  vendor_name: string;
  vendor_code?: string;
  existing_card_id?: number | null;
  previous_net_rate?: number | null;
  moq: number | null;
  mrp: number | null;
  net_rate: number | null;
  lead_time_days: number | null;
}

@Component({
  selector: 'app-rate-card-form-dialog',
  standalone: true,
  imports: [
    FormsModule, DecimalPipe, MatDialogModule, MatButtonModule,
    MatFormFieldModule, MatInputModule, MatIconModule, MatProgressSpinnerModule, MatTooltipModule,
  ],
  template: `
    <h2 mat-dialog-title>{{ data.card ? 'Revise Rate Card' : 'Add / Revise Rate Cards by Product' }}</h2>
    <mat-dialog-content>
      <!-- Step 1: Select Product First -->
      <div class="product-section">
        <div class="section-label">1. Product Details (UOM locked from Item Master)</div>
        <div class="product-grid">
          <mat-form-field appearance="outline" subscriptSizing="dynamic" class="span-2">
            <mat-label>Product *</mat-label>
            <input matInput readonly required [value]="product()?.name ?? ''" (click)="pickProduct()"
                   [disabled]="!!data.card" placeholder="Choose a product first" />
            @if (!data.card) { <mat-icon matSuffix>search</mat-icon> }
            @if (product(); as p) {
              <mat-hint>Item master: ₹{{ +(p.net_rate ?? 0) | number:'1.2-2' }} / {{ p.unit || 'Nos' }} · GST {{ gstRate() }}%</mat-hint>
            }
          </mat-form-field>

          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>Product Code</mat-label>
            <input matInput readonly disabled [value]="product()?.code || '—'" />
          </mat-form-field>

          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>Client Product Code</mat-label>
            <input matInput readonly disabled [value]="product()?.entity_code || '—'" />
          </mat-form-field>

          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>UOM (Item Master)</mat-label>
            <input matInput readonly disabled [value]="product()?.unit || '—'" />
            <mat-hint>Locked from Product Master</mat-hint>
          </mat-form-field>
        </div>
      </div>

      <!-- Step 2: Vendor-Wise Rates for Selected Product -->
      @if (product()) {
        <div class="vendors-section">
          <div class="vendors-head">
            <div>
              <div class="section-label" style="margin-bottom:2px;">2. Vendor Rate Cards (1 unique card per vendor)</div>
              <span class="sub-hint">Existing vendor rates load automatically for price revision. Add new vendors below.</span>
            </div>
            @if (loadingExisting()) {
              <mat-spinner diameter="20" />
            }
          </div>

          @for (row of rows(); track $index) {
            <div class="vendor-row-card" [class.highlight-card]="data.card?.vendor_id === row.vendor_id">
              <div class="row-top">
                <mat-form-field appearance="outline" subscriptSizing="dynamic" class="vendor-picker">
                  <mat-label>Vendor *</mat-label>
                  <input matInput readonly required
                         [value]="row.vendor_name"
                         [disabled]="!!row.existing_card_id"
                         (click)="!row.existing_card_id && pickVendor($index)"
                         placeholder="Choose vendor" />
                  @if (!row.existing_card_id) { <mat-icon matSuffix>search</mat-icon> }
                  @if (row.vendor_code) { <mat-hint>{{ row.vendor_code }}</mat-hint> }
                </mat-form-field>

                <div class="row-badges">
                  @if (row.existing_card_id) {
                    <span class="rev-badge">
                      Previous Rate: ₹{{ +(row.previous_net_rate ?? 0) | number:'1.2-2' }}
                    </span>
                  } @else {
                    <span class="new-badge">New Vendor Rate</span>
                  }
                  @if (!row.existing_card_id && rows().length > 1) {
                    <button mat-icon-button type="button" color="warn" matTooltip="Remove row" (click)="removeRow($index)">
                      <mat-icon>delete_outline</mat-icon>
                    </button>
                  }
                </div>
              </div>

              <div class="terms-grid">
                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>UOM</mat-label>
                  <input matInput readonly disabled [value]="product()?.unit || 'Nos'" />
                </mat-form-field>

                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>MOQ</mat-label>
                  <input matInput type="number" min="0" step="any" [(ngModel)]="row.moq"
                         (wheel)="$any($event.target).blur()" />
                </mat-form-field>

                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>MRP (incl GST)</mat-label>
                  <span matTextPrefix>₹&nbsp;</span>
                  <input matInput type="number" min="0" step="0.01" [(ngModel)]="row.mrp"
                         (wheel)="$any($event.target).blur()" />
                  @if (isRowAboveMrp(row)) { <mat-hint class="warn">Gross above MRP</mat-hint> }
                </mat-form-field>

                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>Net Price (excl tax) *</mat-label>
                  <span matTextPrefix>₹&nbsp;</span>
                  <input matInput type="number" min="0.01" step="0.01" required [(ngModel)]="row.net_rate"
                         (wheel)="$any($event.target).blur()" />
                </mat-form-field>

                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>Gross Price (incl tax)</mat-label>
                  <span matTextPrefix>₹&nbsp;</span>
                  <input matInput readonly disabled [value]="rowGross(row) == null ? '' : (rowGross(row)! | number:'1.2-2')" />
                  <mat-hint>Net + {{ gstRate() }}% GST</mat-hint>
                </mat-form-field>

                <mat-form-field appearance="outline" subscriptSizing="dynamic">
                  <mat-label>Lead Time (days)</mat-label>
                  <input matInput type="number" min="0" step="1" [(ngModel)]="row.lead_time_days"
                         (wheel)="$any($event.target).blur()" />
                </mat-form-field>
              </div>
            </div>
          }

          <div style="padding-top:6px;">
            <button mat-stroked-button color="primary" type="button" (click)="addRow()" [disabled]="!canAddMoreVendors()">
              <mat-icon>add</mat-icon> Add Vendor Rate
            </button>
          </div>
        </div>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button mat-dialog-close>Cancel</button>
      <button mat-raised-button color="primary" [disabled]="!canSave() || saving()" (click)="save()">
        @if (saving()) { <mat-spinner diameter="18" /> } @else { Save Rate Card(s) }
      </button>
    </mat-dialog-actions>
  `,
  styles: [`
    .product-section { background:#faf9f6; border:1px solid #e8e7e2; border-radius:10px; padding:12px 14px; margin-bottom:14px; }
    .section-label { font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-2); margin-bottom:10px; }
    .product-grid { display:grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap:8px 12px; }
    .span-2 { grid-column: 1 / -1; }
    .vendors-section { display:flex; flex-direction:column; gap:10px; }
    .vendors-head { display:flex; justify-content:space-between; align-items:center; }
    .sub-hint { font-size:12px; color:var(--text-3); }
    .vendor-row-card { border:1px solid var(--border); border-radius:10px; padding:12px; background:#fff; }
    .vendor-row-card.highlight-card { border-color:var(--brand); box-shadow:0 0 0 1px var(--brand); }
    .row-top { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; margin-bottom:10px; flex-wrap:wrap; }
    .vendor-picker { flex:1; min-width:240px; }
    .row-badges { display:flex; align-items:center; gap:6px; padding-top:6px; }
    .rev-badge { font-size:11.5px; font-weight:600; background:#fef3c7; color:#92400e; padding:3px 9px; border-radius:999px; }
    .new-badge { font-size:11.5px; font-weight:600; background:#dcfce7; color:#166534; padding:3px 9px; border-radius:999px; }
    .terms-grid { display:grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap:8px; }
    .warn { color:#b91c1c; }
    input[readonly]:not([disabled]) { cursor:pointer; }
    @media (max-width: 780px) {
      .product-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .terms-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
  `],
})
export class RateCardFormDialogComponent implements OnInit {
  private http = inject(HttpClient);
  private dialog = inject(MatDialog);
  private notify = inject(NotificationService);
  private dialogRef = inject(MatDialogRef<RateCardFormDialogComponent>);
  data: { card: RateCard | null } = inject(MAT_DIALOG_DATA);

  saving = signal(false);
  loadingExisting = signal(false);
  vendors = signal<Named[]>([]);
  products = signal<Named[]>([]);
  productId = signal<number | null>(this.data.card?.product_id ?? null);
  rows = signal<VendorRateRow[]>([]);

  product = computed<Named | null>(() => {
    const pid = this.productId();
    return this.products().find(p => p.id === pid) ?? this.data.card?.product ?? null;
  });
  gstRate = computed(() => +(this.product()?.gst_rate ?? 0));

  ngOnInit() {
    this.http.get<Named[]>(`${environment.apiUrl}/vendors`).subscribe(v => this.vendors.set(v.filter(x => x.is_active !== false)));
    this.http.get<Named[]>(`${environment.apiUrl}/products`).subscribe(p => this.products.set(p.filter(x => x.is_active !== false)));

    if (this.data.card) {
      this.loadExistingForProduct(this.data.card.product_id, this.data.card.vendor_id);
    }
  }

  pickProduct() {
    if (this.data.card) return;
    this.pick(
      'Choose product',
      this.products().map(p => ({ id: p.id, name: p.name, sub: [p.code, p.entity_code].filter(Boolean).join(' · '), badge: p.unit })),
      this.productId(),
      id => {
        this.productId.set(id);
        this.loadExistingForProduct(id);
      },
    );
  }

  private loadExistingForProduct(productId: number, focusVendorId?: number) {
    this.loadingExisting.set(true);
    this.http.get<RateCard[]>(`${environment.apiUrl}/rate-cards`, { params: { product_id: productId } }).subscribe({
      next: cards => {
        this.loadingExisting.set(false);
        const mapped: VendorRateRow[] = cards.map(c => ({
          vendor_id: c.vendor_id,
          vendor_name: c.vendor?.name ?? 'Vendor',
          vendor_code: [c.vendor?.global_vendor_code, c.vendor?.entity_code].filter(Boolean).join(' · '),
          existing_card_id: c.id,
          previous_net_rate: +c.net_rate,
          moq: c.moq != null ? +c.moq : null,
          mrp: c.mrp != null ? +c.mrp : null,
          net_rate: +c.net_rate,
          lead_time_days: c.lead_time_days ?? null,
        }));
        if (focusVendorId) {
          mapped.sort((a, b) => (a.vendor_id === focusVendorId ? -1 : b.vendor_id === focusVendorId ? 1 : 0));
        }
        this.rows.set(mapped.length ? mapped : [this.blankRow()]);
      },
      error: () => {
        this.loadingExisting.set(false);
        this.rows.set([this.blankRow()]);
      },
    });
  }

  private blankRow(): VendorRateRow {
    return {
      vendor_id: null,
      vendor_name: '',
      existing_card_id: null,
      previous_net_rate: null,
      moq: null,
      mrp: null,
      net_rate: null,
      lead_time_days: null,
    };
  }

  addRow() {
    this.rows.update(list => [...list, this.blankRow()]);
  }

  removeRow(index: number) {
    this.rows.update(list => list.filter((_, i) => i !== index));
  }

  canAddMoreVendors(): boolean {
    const used = new Set(this.rows().map(r => r.vendor_id).filter(Boolean));
    return this.vendors().some(v => !used.has(v.id));
  }

  pickVendor(index: number) {
    const usedIds = new Set(
      this.rows()
        .filter((_, i) => i !== index)
        .map(r => r.vendor_id)
        .filter((id): id is number => id != null)
    );
    const available = this.vendors().filter(v => !usedIds.has(v.id));
    if (!available.length) {
      this.notify.info('All active vendors already have a row for this product.');
      return;
    }
    const current = this.rows()[index];
    this.pick(
      'Choose vendor',
      available.map(v => ({ id: v.id, name: v.name, sub: [v.global_vendor_code, v.entity_code].filter(Boolean).join(' · ') })),
      current.vendor_id,
      id => {
        const v = this.vendors().find(x => x.id === id);
        if (!v) return;
        this.rows.update(list => list.map((r, i) => i === index
          ? { ...r, vendor_id: v.id, vendor_name: v.name, vendor_code: [v.global_vendor_code, v.entity_code].filter(Boolean).join(' · ') }
          : r));
      },
    );
  }

  rowGross(row: VendorRateRow): number | null {
    return row.net_rate && +row.net_rate > 0 ? grossPrice(row.net_rate, this.gstRate()) : null;
  }

  isRowAboveMrp(row: VendorRateRow): boolean {
    const gross = this.rowGross(row);
    return !!row.mrp && +row.mrp > 0 && gross != null && gross > +row.mrp;
  }

  canSave(): boolean {
    if (!this.product() || this.loadingExisting()) return false;
    const activeRows = this.rows();
    if (!activeRows.length) return false;
    return activeRows.every(r =>
      r.vendor_id != null &&
      r.net_rate != null && +r.net_rate > 0 &&
      !this.isRowAboveMrp(r)
    );
  }

  private pick(title: string, options: SearchSelectOption[], currentId: number | null, done: (id: number) => void) {
    this.dialog.open(SearchSelectDialogComponent, {
      width: '460px', maxWidth: '92vw', autoFocus: 'input', position: { top: '12vh' },
      data: { title, options, currentId },
    }).afterClosed().subscribe((id: number | undefined) => { if (id != null) done(id); });
  }

  save() {
    if (!this.canSave() || !this.product()) return;
    this.saving.set(true);
    const body = {
      product_id: this.product()!.id,
      rows: this.rows().map(r => ({
        vendor_id: r.vendor_id,
        moq: r.moq != null && `${r.moq}` !== '' ? +r.moq : null,
        mrp: r.mrp != null && `${r.mrp}` !== '' ? +r.mrp : null,
        net_rate: +r.net_rate!,
        lead_time_days: r.lead_time_days != null && `${r.lead_time_days}` !== '' ? +r.lead_time_days : null,
      })),
    };

    this.http.post<{ message: string }>(`${environment.apiUrl}/rate-cards/batch`, body).subscribe({
      next: res => {
        this.notify.success(res?.message || 'Rate card(s) saved.');
        this.dialogRef.close(true);
      },
      error: (err: any) => {
        const errorsObj = err.error?.errors;
        const firstErr = errorsObj ? Object.values(errorsObj).flat()[0] : null;
        this.notify.error((firstErr as string) || err.error?.message || err.error?.error || 'Save failed.');
        this.saving.set(false);
      },
    });
  }
}
