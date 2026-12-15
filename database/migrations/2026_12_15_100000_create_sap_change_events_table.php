<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * TD-15: events read from the SAP change queue @ZWEBSYNCQ. Each SAP event (company + Code) is stored and
     * processed once; the newest stored SAP time is the cursor of the next read.
     */
    public function up(): void
    {
        Schema::create('sap_change_events', function (Blueprint $table) {
            $table->id();
            $table->string('company_db', 50);
            $table->string('code', 50);
            $table->string('object_type', 20);
            $table->string('object_key', 50);
            $table->char('action', 1);
            // UTC text exactly as SAP wrote it (YYYY-MM-DD HH24:MI:SS.FF3); text order equals time order.
            $table->string('sap_created_at', 27);
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('skip_reason', 50)->nullable();
            $table->text('last_error')->nullable();
            $table->json('purchase_request_ids')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_db', 'code'], 'sap_change_events_company_code_unique');
            $table->index(['company_db', 'sap_created_at'], 'sap_change_events_company_created_index');
            $table->index(['company_db', 'status'], 'sap_change_events_company_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sap_change_events');
    }
};
