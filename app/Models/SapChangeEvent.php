<?php

namespace App\Models;

use App\Domain\Sap\Enums\ChangeEventStatus;
use Database\Factories\SapChangeEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** TD-15: one event of the SAP change queue @ZWEBSYNCQ, processed once per company and SAP `Code`. */
#[Fillable(['company_db', 'code', 'object_type', 'object_key', 'action', 'sap_created_at', 'status', 'attempts', 'skip_reason', 'last_error', 'purchase_request_ids', 'processed_at'])]
class SapChangeEvent extends Model
{
    /** @use HasFactory<SapChangeEventFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => ChangeEventStatus::class,
            'attempts' => 'integer',
            'purchase_request_ids' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
