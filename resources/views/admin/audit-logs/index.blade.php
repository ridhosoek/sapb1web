@extends('layouts.app')

@section('title', 'Audit Log')
@section('page-title', 'Audit Log')
@section('page-subtitle', 'Riwayat tindakan penting pada database SAP yang sedang dipilih. Log lama tanpa identitas database mungkin tidak tampil.')

@section('content')
    <section class="operational-panel mb-3">
        <div class="panel-body">
            <form method="GET" action="{{ route('admin.audit-logs.index') }}" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label" for="audit-event">Aktivitas</label>
                    <select class="form-select" id="audit-event" name="event">
                        <option value="">Semua aktivitas</option>
                        @foreach($events as $event)
                            <option value="{{ $event }}" @selected(($filters['event'] ?? '') === $event)>{{ str($event)->replace(['.', '_'], ' ')->title() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="audit-actor">Nama pelaku</label>
                    <input class="form-control" id="audit-actor" name="actor" value="{{ $filters['actor'] ?? '' }}" maxlength="100" placeholder="Cari nama">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="audit-document">ID dokumen</label>
                    <input class="form-control" id="audit-document" name="document_id" type="number" min="1" value="{{ $filters['document_id'] ?? '' }}" placeholder="ID portal">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="audit-from">Dari tanggal</label>
                    <input class="form-control" id="audit-from" name="from" type="date" value="{{ $filters['from'] ?? '' }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="audit-to">Sampai tanggal</label>
                    <input class="form-control" id="audit-to" name="to" type="date" value="{{ $filters['to'] ?? '' }}">
                </div>
                <div class="col-md-1 d-flex gap-1">
                    <button class="btn btn-primary" type="submit">Cari</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.audit-logs.index') }}" aria-label="Reset filter"><i class="fa-solid fa-rotate-left"></i></a>
                </div>
            </form>
        </div>
    </section>

    <section class="operational-panel">
        <header class="panel-header"><h2 class="panel-title">Riwayat Aktivitas</h2><span class="badge text-bg-light border">{{ $logs->total() }} catatan</span></header>
        <div class="table-responsive">
            <table class="table table-hover table-operational">
                <thead><tr><th>Waktu</th><th>Aktivitas</th><th>Pelaku</th><th>Objek</th><th>IP</th><th>Ringkasan</th></tr></thead>
                <tbody>
                @forelse($logs as $log)
                    @php
                        $summary = collect(['warehouse_code', 'document_type', 'previous_status', 'outcome', 'step_order', 'sap_doc_num', 'file_count', 'checked_at'])
                            ->mapWithKeys(fn (string $key): array => [$key => data_get($log->metadata, $key)])
                            ->filter(fn (mixed $value): bool => is_scalar($value) && $value !== '');
                        $safeChangeFields = ['name', 'role', 'pool', 'department', 'warehouse_code', 'document_type', 'submitter_id', 'is_active', 'approver_ids'];
                        $before = data_get($log->metadata, 'before');
                        $after = data_get($log->metadata, 'after');
                        $formatAuditValue = static fn (mixed $value): string => is_array($value)
                            ? implode(', ', array_filter($value, 'is_scalar'))
                            : (is_bool($value) ? ($value ? 'Ya' : 'Tidak') : (is_scalar($value) ? (string) $value : '—'));
                        if (is_array($after)) {
                            foreach ($safeChangeFields as $field) {
                                if (! array_key_exists($field, $after) || (is_array($before) && ($before[$field] ?? null) === $after[$field])) {
                                    continue;
                                }
                                $label = (string) str($field)->replace('_', ' ')->title();
                                $summary[$label] = is_array($before) && array_key_exists($field, $before)
                                    ? $formatAuditValue($before[$field]).' → '.$formatAuditValue($after[$field])
                                    : $formatAuditValue($after[$field]);
                            }
                        }
                    @endphp
                    <tr>
                        <td class="mono text-nowrap">{{ $log->created_at->format('d/m/Y H:i:s') }}</td>
                        <td>{{ str($log->event)->replace(['.', '_'], ' ')->title() }}</td>
                        <td>{{ $log->actor?->name ?? ($log->actor_id ? 'User #'.$log->actor_id : 'Sistem / belum dikenal') }}</td>
                        <td class="mono">{{ $log->auditable_id && $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : '—' }}</td>
                        <td class="mono">{{ $log->ip_address ?? '—' }}</td>
                        <td class="small">{{ $summary->map(fn (mixed $value, string $key): string => str($key)->replace('_', ' ')->title().': '.$value)->implode(' · ') ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="empty-state"><i class="fa-regular fa-clock"></i>Belum ada aktivitas dalam cakupan dan filter ini.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())<div class="panel-body border-top">{{ $logs->links() }}</div>@endif
    </section>
@endsection
