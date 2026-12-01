<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['dispatch_id', 'preparation_owner', 'failure_outcome_id'] as $column) {
            if (!Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', fn (Blueprint $table) => $table->uuid($column)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['failure_outcome_id', 'preparation_owner', 'dispatch_id'] as $column) {
            if (Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
