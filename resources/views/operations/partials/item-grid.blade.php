@php
    $isPurchaseRequest = $context === 'purchase-request';
    $lines = old('lines', [['quantity' => 1, 'requested_quantity' => 1]]);
    $selectedVehicles = $selectedVehicles ?? collect();
    $serialSelection = ! $isPurchaseRequest && app(\App\Application\Inventory\GoodsIssueSerialSelection::class)->isEnabled();
@endphp

<div class="table-responsive">
    <table class="table table-operational detail-grid" data-item-grid aria-label="Detail barang" @if($serialSelection) data-serial-url="{{ route('lookups.serials') }}" @endif>
        <thead>
        <tr>
            <th style="width: 42px">#</th>
            <th style="min-width: 300px">Item No</th>
            <th style="min-width: 200px">Description</th>
            <th style="min-width: 280px">Nopol <span class="text-secondary fw-normal">(Opsional)</span></th>
            <th style="min-width: 130px">KM Akhir</th>
            @if($isPurchaseRequest)
                <th style="width: 120px">Required Qty</th>
                <th style="width: 100px">UoM Master</th>
                <th style="min-width: 170px">Satuan PR</th>
                <th style="min-width: 260px">Free Text</th>
            @else
                <th style="min-width: 300px">Tipe Pengeluaran / COA</th>
                <th style="width: 120px">Qty FPK</th>
                <th style="width: 120px">Qty Issue</th>
                <th style="width: 120px">Available</th>
                <th style="min-width: 230px">Serial Number</th>
            @endif
            @unless($isPurchaseRequest)<th style="width: 90px">UoM</th>@endunless
            <th class="text-end" style="width: 90px">Action</th>
        </tr>
        </thead>
        <tbody>
        @foreach($lines as $index => $line)
            @php($selectedItem = $selectedItems->get((int) ($line['item_id'] ?? 0)))
            @php($selectedVehicle = $selectedVehicles->get((int) ($line['vehicle_cost_center_id'] ?? 0)))
            @php($selectedStock = $isPurchaseRequest ? null : $selectedItem?->warehouseStocks?->first())
            <tr @if($serialSelection) data-serial-requirement="{{ $selectedItem?->serialIssueRequirement()->value }}" @endif>
                <td class="text-secondary">{{ $loop->iteration }}</td>
                <td>
                    <div class="item-combobox" data-item-combobox data-url="{{ route('lookups.items', ['context' => $context]) }}">
                        <input type="hidden" name="lines[{{ $index }}][item_id]" value="{{ $line['item_id'] ?? '' }}" data-item-value>
                        <button class="item-combobox-toggle" type="button" data-item-toggle aria-haspopup="listbox" aria-expanded="false">
                            <span data-item-label>{{ $selectedItem ? $selectedItem->item_code.' — '.$selectedItem->item_name : 'Pilih atau cari item' }}</span>
                            <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div class="item-combobox-dropdown d-none" data-item-dropdown>
                            <div class="item-combobox-search">
                                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" data-item-search placeholder="Cari ItemCode atau ItemName..." autocomplete="off" aria-label="Cari item">
                            </div>
                            <div class="item-combobox-results" data-item-results role="listbox"></div>
                            <button class="item-combobox-more d-none" type="button" data-item-more>Muat item berikutnya</button>
                        </div>
                        <div class="invalid-feedback">Pilih item terlebih dahulu.</div>
                    </div>
                </td>
                <td class="description-cell" data-item-description>{{ $selectedItem?->item_name ?? '—' }}</td>
                <td>
                    @include('operations.partials.vehicle-combobox', [
                        'inputId' => 'line-'.$index.'-vehicle',
                        'inputName' => 'lines['.$index.'][vehicle_cost_center_id]',
                        'inputValue' => $line['vehicle_cost_center_id'] ?? '',
                        'errorKey' => 'lines.'.$index.'.vehicle_cost_center_id',
                        'selectedVehicle' => $selectedVehicle,
                    ])
                </td>
                <td><input class="form-control form-control-sm" type="number" name="lines[{{ $index }}][ending_km]" min="0" step="1" value="{{ $line['ending_km'] ?? '' }}" required></td>
                @if($isPurchaseRequest)
                    <td><input class="form-control form-control-sm" type="number" name="lines[{{ $index }}][quantity]" min="0.01" step="0.01" value="{{ $line['quantity'] ?? 1 }}" data-quantity required></td>
                    <td class="mono" data-item-uom>{{ $selectedItem?->inventory_uom ?? '—' }}</td>
                    <td>
                        <div data-uom-picker data-uom-url-template="{{ route('lookups.items.uoms', ['item' => '__ITEM__']) }}">
                            <input class="form-control form-control-sm" data-uom-manual name="lines[{{ $index }}][manual_uom]" maxlength="100" value="{{ $line['manual_uom'] ?? '' }}" placeholder="Contoh: DUS" aria-label="Satuan manual">
                            <select class="form-select form-select-sm d-none" data-uom-select aria-label="Kode satuan SAP" disabled required>
                                <option value="">Pilih satuan</option>
                            </select>
                            <small class="text-secondary" data-uom-status></small>
                        </div>
                    </td>
                    <td><input class="form-control form-control-sm" name="lines[{{ $index }}][free_text]" maxlength="100" value="{{ $line['free_text'] ?? '' }}" placeholder="Keterangan baris (opsional)"></td>
                @else
                    <td>
                        <select class="form-select form-select-sm" name="lines[{{ $index }}][issue_type_id]" required>
                            <option value="">Pilih tipe pengeluaran</option>
                            @foreach($issueTypes as $issueType)
                                @php($accountCode = $issueType->sap_account_code)
                                <option value="{{ $issueType->id }}" @selected((string) ($line['issue_type_id'] ?? '') === (string) $issueType->id)>
                                    {{ $issueType->code }} — {{ $issueType->sap_type_name }}{{ filled($accountCode) ? ' / '.$accountCode : '' }}
                                </option>
                            @endforeach
                        </select>
                    </td>
                    <td><input class="form-control form-control-sm" type="number" name="lines[{{ $index }}][requested_quantity]" min="0.01" step="0.01" value="{{ $line['requested_quantity'] ?? 1 }}" required></td>
                    <td><input class="form-control form-control-sm" type="number" name="lines[{{ $index }}][quantity]" min="0.01" step="0.01" max="{{ $selectedStock?->available_stock }}" value="{{ $line['quantity'] ?? 1 }}" data-quantity required></td>
                    <td class="mono text-end" data-item-available>{{ $selectedStock ? number_format((float) $selectedStock->available_stock, 2, ',', '.') : '—' }}</td>
                    @if($serialSelection)
                        @include('operations.partials.serial-cell', ['index' => $index, 'picked' => $line['serial_system_numbers'] ?? [], 'requirement' => $selectedItem?->serialIssueRequirement()->value])
                    @else
                    <td><textarea class="form-control form-control-sm mono-field" name="lines[{{ $index }}][serial_numbers]" rows="1" maxlength="3299" placeholder="Wajib untuk ban; maks. 32 karakter/serial">{{ is_array($line['serial_numbers'] ?? null) ? implode(PHP_EOL, $line['serial_numbers']) : ($line['serial_numbers'] ?? '') }}</textarea></td>
                    @endif
                @endif
                @unless($isPurchaseRequest)<td class="mono" data-item-uom>{{ $selectedItem?->inventory_uom ?? '—' }}</td>@endunless
                <td class="text-end"><button class="btn btn-sm btn-outline-danger" type="button" data-remove-line aria-label="Hapus baris"><i class="fa-solid fa-trash"></i></button></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

<template data-line-template>
    <tr>
        <td class="text-secondary">+</td>
        <td>
            <div class="item-combobox" data-item-combobox data-url="{{ route('lookups.items', ['context' => $context]) }}">
                <input type="hidden" name="lines[__INDEX__][item_id]" data-item-value>
                <button class="item-combobox-toggle" type="button" data-item-toggle aria-haspopup="listbox" aria-expanded="false">
                    <span data-item-label>Pilih atau cari item</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="item-combobox-dropdown d-none" data-item-dropdown>
                    <div class="item-combobox-search">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" data-item-search placeholder="Cari ItemCode atau ItemName..." autocomplete="off" aria-label="Cari item">
                    </div>
                    <div class="item-combobox-results" data-item-results role="listbox"></div>
                    <button class="item-combobox-more d-none" type="button" data-item-more>Muat item berikutnya</button>
                </div>
                <div class="invalid-feedback">Pilih item terlebih dahulu.</div>
            </div>
        </td>
        <td class="description-cell" data-item-description>—</td>
        <td>
            @include('operations.partials.vehicle-combobox', [
                'inputId' => 'line-__INDEX__-vehicle',
                'inputName' => 'lines[__INDEX__][vehicle_cost_center_id]',
                'inputValue' => '',
                'errorKey' => 'lines.__INDEX__.vehicle_cost_center_id',
                'selectedVehicle' => null,
            ])
        </td>
        <td><input class="form-control form-control-sm" type="number" name="lines[__INDEX__][ending_km]" min="0" step="1" required></td>
        @if($isPurchaseRequest)
            <td><input class="form-control form-control-sm" type="number" name="lines[__INDEX__][quantity]" min="0.01" step="0.01" value="1" data-quantity required></td>
            <td class="mono" data-item-uom>—</td>
            <td>
                <div data-uom-picker data-uom-url-template="{{ route('lookups.items.uoms', ['item' => '__ITEM__']) }}">
                    <input class="form-control form-control-sm" data-uom-manual name="lines[__INDEX__][manual_uom]" maxlength="100" placeholder="Contoh: DUS" aria-label="Satuan manual">
                    <select class="form-select form-select-sm d-none" data-uom-select aria-label="Kode satuan SAP" disabled required>
                        <option value="">Pilih satuan</option>
                    </select>
                    <small class="text-secondary" data-uom-status></small>
                </div>
            </td>
            <td><input class="form-control form-control-sm" name="lines[__INDEX__][free_text]" maxlength="100" placeholder="Keterangan baris (opsional)"></td>
        @else
            <td>
                <select class="form-select form-select-sm" name="lines[__INDEX__][issue_type_id]" required>
                    <option value="">Pilih tipe pengeluaran</option>
                    @foreach($issueTypes as $issueType)
                        @php($accountCode = $issueType->sap_account_code)
                        <option value="{{ $issueType->id }}">
                            {{ $issueType->code }} — {{ $issueType->sap_type_name }}{{ filled($accountCode) ? ' / '.$accountCode : '' }}
                        </option>
                    @endforeach
                </select>
            </td>
            <td><input class="form-control form-control-sm" type="number" name="lines[__INDEX__][requested_quantity]" min="0.01" step="0.01" value="1" required></td>
            <td><input class="form-control form-control-sm" type="number" name="lines[__INDEX__][quantity]" min="0.01" step="0.01" value="1" data-quantity required></td>
            <td class="mono text-end" data-item-available>—</td>
            @if($serialSelection)
                @include('operations.partials.serial-cell', ['index' => '__INDEX__', 'picked' => [], 'requirement' => ''])
            @else
            <td><textarea class="form-control form-control-sm mono-field" name="lines[__INDEX__][serial_numbers]" rows="1" maxlength="3299" placeholder="Wajib untuk ban; maks. 32 karakter/serial"></textarea></td>
            @endif
        @endif
        @unless($isPurchaseRequest)<td class="mono" data-item-uom>—</td>@endunless
        <td class="text-end"><button class="btn btn-sm btn-outline-danger" type="button" data-remove-line aria-label="Hapus baris"><i class="fa-solid fa-trash"></i></button></td>
    </tr>
</template>
