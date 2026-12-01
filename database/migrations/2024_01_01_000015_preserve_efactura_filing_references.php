<?php

declare(strict_types=1);

use BeeCoded\EFactura\Models\EfacturaUpload;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['transmission_attempt_id', 'earlier_upload_index', 'disputed_issuer_cui'] as $column) {
            if (!Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', function (Blueprint $table) use ($column): void {
                    if ($column === 'transmission_attempt_id') {
                        $table->uuid($column)->nullable();
                    } else {
                        $table->string($column, 64)->nullable();
                    }
                });
            }
        }
        if (!Schema::hasTable('efactura_filing_references')) {
            Schema::create('efactura_filing_references', function (Blueprint $table): void {
                $table->id();
                $table->foreignIdFor(EfacturaUpload::class, 'upload_id')->constrained('efactura_uploads')->cascadeOnDelete();
                $table->string('issuer_cui', 64);
                $table->string('attempt_id', 80);
                $table->string('upload_index');
                $table->string('kind', 20);
                $table->boolean('disputed')->default(false);
                $table->string('status', 24);
                $table->string('failure_reason', 32)->nullable();
                $table->string('download_id')->nullable();
                foreach (['xml_disk', 'xml_path', 'response_disk', 'response_path', 'response_verification'] as $column) {
                    $table->string($column)->nullable();
                }
                $table->timestamp('created_at');
                $table->unique(['upload_id', 'attempt_id', 'upload_index', 'kind'], 'efactura_reference_identity');
                $table->index(['issuer_cui', 'upload_index'], 'efactura_reference_issuer_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efactura_filing_references');
        foreach (['transmission_attempt_id', 'earlier_upload_index', 'disputed_issuer_cui'] as $column) {
            if (Schema::hasColumn('efactura_uploads', $column)) {
                Schema::table('efactura_uploads', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
