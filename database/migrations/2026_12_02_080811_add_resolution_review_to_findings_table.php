<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An admin confirms ("Đã xem") that a finding the team was alerted about closed by itself: who did and when. Until
     * then the Overview lists it under "Đã khắc phục". Findings that closed before this migration count as confirmed,
     * so the Overview does not open on the whole history.
     */
    public function up(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->timestamp('resolution_reviewed_at')->nullable()->after('acknowledged_by');
            $table->foreignId('resolution_reviewed_by')->nullable()->after('resolution_reviewed_at')->constrained('users')->nullOnDelete();
        });

        DB::table('findings')
            ->where('state', 'resolved')
            ->update(['resolution_reviewed_at' => DB::raw('coalesce(resolved_at, updated_at)')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolution_reviewed_by');
            $table->dropColumn('resolution_reviewed_at');
        });
    }
};
