<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['actor_id', 'event', 'auditable_type', 'auditable_id', 'metadata', 'ip_address', 'created_at'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function scopeForCompany(Builder $query, string $companyDb): Builder
    {
        return $query->where(function (Builder $scope) use ($companyDb): void {
            $scope->where(function (Builder $documents) use ($companyDb): void {
                $documents->where('auditable_type', SapDocument::class)
                    ->whereIn('auditable_id', SapDocument::query()->select('id')->forCompany($companyDb));
            })->orWhere(function (Builder $otherEvents) use ($companyDb): void {
                $otherEvents->where(function (Builder $types): void {
                    $types->whereNull('auditable_type')
                        ->orWhere('auditable_type', '!=', SapDocument::class);
                })->where('metadata->company_db', $companyDb);
            });
        });
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }
}
