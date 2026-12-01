<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('efactura_uploads', 'upload_index_origin')) {
            Schema::table('efactura_uploads', fn (Blueprint $table) => $table->string('upload_index_origin', 16)->nullable());
        }
        if (!Schema::hasColumn('efactura_uploads', 'conflicting_upload_index')) {
            Schema::table('efactura_uploads', fn (Blueprint $table) => $table->string('conflicting_upload_index', 64)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efactura_uploads', 'conflicting_upload_index')) {
            Schema::table('efactura_uploads', fn (Blueprint $table) => $table->dropColumn('conflicting_upload_index'));
        }
        if (Schema::hasColumn('efactura_uploads', 'upload_index_origin')) {
            Schema::table('efactura_uploads', fn (Blueprint $table) => $table->dropColumn('upload_index_origin'));
        }
    }
};
