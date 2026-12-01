<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['xml_disk', 'response_disk'] as $column) {
            if (!Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', fn (Blueprint $table) => $table->string($column)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['response_disk', 'xml_disk'] as $column) {
            if (Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
