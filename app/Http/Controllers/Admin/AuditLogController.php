<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Integration\Sap\SapCompanyContext;
use App\Models\AuditLog;
use App\Models\SapDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    public function __invoke(Request $request, SapCompanyContext $companies): View
    {
        $filters = $request->validate([
            'event' => ['nullable', 'string', 'max:100'],
            'actor' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'document_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $companyLogs = AuditLog::query()->forCompany($companies->current());
        $actorSearch = trim((string) ($filters['actor'] ?? ''));
        $escapedActorSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $actorSearch);

        return view('admin.audit-logs.index', [
            'logs' => (clone $companyLogs)
                ->with('actor:id,name')
                ->when(filled($filters['event'] ?? null), fn (Builder $query) => $query->where('event', $filters['event']))
                ->when($actorSearch !== '', fn (Builder $query) => $query->whereHas('actor', fn (Builder $actors) => $actors->where('name', 'like', "%{$escapedActorSearch}%")))
                ->when(filled($filters['from'] ?? null), fn (Builder $query) => $query->whereDate('created_at', '>=', $filters['from']))
                ->when(filled($filters['to'] ?? null), fn (Builder $query) => $query->whereDate('created_at', '<=', $filters['to']))
                ->when(filled($filters['document_id'] ?? null), fn (Builder $query) => $query
                    ->where('auditable_type', SapDocument::class)
                    ->where('auditable_id', $filters['document_id']))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(30)
                ->withQueryString(),
            'events' => (clone $companyLogs)->distinct()->orderBy('event')->pluck('event'),
            'filters' => $filters,
        ]);
    }
}
