<?php

/*
 * This file is part of the Laravel e-Factura package.
 *
 * (c) BEE-CODED <dev.ttl@beecoded.ro>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BeeCoded\EFactura\Traits;

use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Models\EfacturaUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphOne;

trait HasEfacturaUpload
{
    /**
     * Get the e-factura upload record for this model.
     *
     * @return MorphOne<EfacturaUpload, $this>
     */
    public function efacturaUpload(): MorphOne
    {
        return $this->morphOne(EfacturaUpload::class, 'uploadable');
    }

    /**
     * Check if this model has been uploaded to e-Factura.
     *
     * Uses exists() query when relationship is not loaded to avoid N+1 in loops.
     */
    public function isUploadedToEfactura(): bool
    {
        if ($this->relationLoaded('efacturaUpload')) {
            return $this->efacturaUpload !== null;
        }

        return $this->efacturaUpload()->exists();
    }

    /**
     * Get the e-Factura upload status.
     *
     * Returns null if no upload exists. Eager load 'efacturaUpload' for batch operations.
     */
    public function getEfacturaStatus(): ?UploadStatus
    {
        if ($this->relationLoaded('efacturaUpload')) {
            return $this->efacturaUpload?->status;
        }

        return $this->efacturaUpload()->value('status');
    }

    /**
     * Check if e-Factura processing is complete (success or failure).
     */
    public function isEfacturaProcessed(): bool
    {
        $status = $this->getEfacturaStatus();

        return in_array($status, [
            UploadStatus::Completed,
            UploadStatus::Failed,
        ]);
    }

    /**
     * Get the e-Factura response file path (ZIP from ANAF).
     *
     * Eager load 'efacturaUpload' for batch operations.
     */
    public function getEfacturaResponsePath(): ?string
    {
        if ($this->relationLoaded('efacturaUpload')) {
            return $this->efacturaUpload?->response_path;
        }

        return $this->efacturaUpload()->value('response_path');
    }

    /**
     * Get the uploaded XML file path.
     *
     * Eager load 'efacturaUpload' for batch operations.
     */
    public function getEfacturaXmlPath(): ?string
    {
        if ($this->relationLoaded('efacturaUpload')) {
            return $this->efacturaUpload?->xml_path;
        }

        return $this->efacturaUpload()->value('xml_path');
    }

    /**
     * Get e-Factura errors if any.
     *
     * Eager load 'efacturaUpload' for batch operations.
     */
    public function getEfacturaErrors(): ?array
    {
        if ($this->relationLoaded('efacturaUpload')) {
            return $this->efacturaUpload?->errors;
        }

        return $this->efacturaUpload()->value('errors');
    }

    /**
     * Scope: Models not yet queued for e-Factura upload.
     */
    public function scopeNotUploadedToEfactura(Builder $query): Builder
    {
        return $query->whereDoesntHave('efacturaUpload');
    }

    /**
     * Scope: Models with specific e-Factura status.
     */
    public function scopeWithEfacturaStatus(Builder $query, UploadStatus $status): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->where('status', $status));
    }

    /**
     * Scope: Models queued but not yet uploaded (pending status).
     */
    public function scopeEfacturaPending(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->where('status', UploadStatus::Pending));
    }

    /**
     * Scope: Models currently being processed (uploading or processing at ANAF).
     */
    public function scopeEfacturaInProgress(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->whereIn('status', [
            UploadStatus::Uploading,
            UploadStatus::Processing,
        ]));
    }

    /**
     * Scope: Models successfully processed by ANAF.
     */
    public function scopeEfacturaCompleted(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->where('status', UploadStatus::Completed));
    }

    /**
     * Scope: Models that failed upload or processing.
     */
    public function scopeEfacturaFailed(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->where('status', UploadStatus::Failed));
    }

    /**
     * Scope: Models with terminal status (completed or failed).
     */
    public function scopeEfacturaProcessed(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q->whereIn('status', [
            UploadStatus::Completed,
            UploadStatus::Failed,
        ]));
    }

    /**
     * Scope: Models awaiting response download (completed, undisputed, no response file yet, and within
     * the 60 days ANAF keeps the archive, so DownloadResponses will fetch it).
     */
    public function scopeEfacturaAwaitingResponse(Builder $query): Builder
    {
        return $query->whereHas('efacturaUpload', fn ($q) => $q
            ->where('status', UploadStatus::Completed)
            ->whereNull('conflicting_upload_index')
            ->whereNotNull('download_id')
            ->whereNull('response_path')
            ->where('processed_at', '>=', now()->subSeconds(60 * 86400)));
    }
}
