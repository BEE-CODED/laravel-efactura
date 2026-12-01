<?php

/*
 * This file is part of the Laravel e-Factura package.
 *
 * (c) BEE-CODED <dev.ttl@beecoded.ro>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BeeCoded\EFactura\Models;

use BeeCoded\EFactura\Enums\FailureReason;
use BeeCoded\EFactura\Enums\ResponseVerification;
use BeeCoded\EFactura\Enums\UploadStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $efactura_token_id
 * @property string $uploadable_type
 * @property int $uploadable_id
 * @property UploadStatus $status
 * @property FailureReason|null $failure_reason
 * @property string|null $upload_index
 * @property string|null $download_id
 * @property string|null $xml_disk
 * @property string|null $response_disk
 * @property string|null $transmission_attempt_id
 * @property string|null $earlier_upload_index
 * @property string|null $disputed_issuer_cui
 * @property string|null $conflicting_upload_index
 * @property string|null $xml_path
 * @property string|null $response_path
 * @property array<string, mixed>|null $errors
 * @property string $standard
 * @property bool $is_extern
 * @property bool $is_self_billed
 * @property bool $is_b2c
 * @property Carbon|null $uploaded_at
 * @property Carbon|null $processed_at
 * @property int $response_attempts
 * @property Carbon|null $response_failed_at
 * @property int $status_failures
 * @property ResponseVerification|null $response_verification
 * @property Carbon|null $next_poll_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read EfacturaToken|null $token
 * @property-read Model $uploadable
 *
 * @method static Builder|static pending()
 * @method static Builder|static awaitingDispatch()
 * @method static Builder|static processing()
 *
 * @property string|null $dispatch_id
 * @property string|null $preparation_owner
 * @property string|null $failure_outcome_id
 * @property string|null $upload_index_origin
 *
 * @method static Builder|static needsStatusCheck()
 * @method static Builder|static needsResponseDownload()
 * @method static Builder|static forToken(EfacturaToken $token)
 */
class EfacturaUpload extends Model
{
    public const INDEX_RECEIPT = 'receipt';

    public const INDEX_LINKED = 'linked';

    public const INDEX_RECOVERED = 'recovered';

    protected $attributes = [
        'is_extern' => false,
        'is_self_billed' => false,
        'is_b2c' => false,
    ];

    protected $fillable = [
        'efactura_token_id',
        'uploadable_type',
        'uploadable_id',
        'status',
        'failure_reason',
        'upload_index',
        'download_id',
        'xml_disk',
        'response_disk',
        'xml_path',
        'response_path',
        'errors',
        'standard',
        'is_extern',
        'is_self_billed',
        'is_b2c',
        'uploaded_at',
        'processed_at',
        'response_attempts',
        'response_failed_at',
        'status_failures',
        'response_verification',
        'next_poll_at',
    ];

    protected $casts = [
        'status' => UploadStatus::class,
        'failure_reason' => FailureReason::class,
        'errors' => 'array',
        'is_extern' => 'boolean',
        'is_self_billed' => 'boolean',
        'is_b2c' => 'boolean',
        'uploaded_at' => 'datetime',
        'processed_at' => 'datetime',
        'response_attempts' => 'integer',
        'response_failed_at' => 'datetime',
        'status_failures' => 'integer',
        'response_verification' => ResponseVerification::class,
        'next_poll_at' => 'datetime',
    ];

    public function token(): BelongsTo
    {
        return $this->belongsTo(EfacturaToken::class, 'efactura_token_id');
    }

    public function uploadable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isPending(): bool
    {
        return $this->status === UploadStatus::Pending;
    }

    public function isProcessing(): bool
    {
        return in_array($this->status, [UploadStatus::Uploading, UploadStatus::Processing]);
    }

    public function isCompleted(): bool
    {
        return $this->status === UploadStatus::Completed;
    }

    public function isFailed(): bool
    {
        return $this->status === UploadStatus::Failed;
    }

    /** Opaque identity of this parked outcome. Pre-4.2 parks keep a distinct legacy identity. */
    public function parkedAttemptId(): ?string
    {
        if (!$this->exists || $this->isFilingHeld() || $this->earlier_upload_index !== null || !$this->isFailed() || $this->failure_reason !== FailureReason::Indeterminate) {
            return null;
        }

        return $this->failure_outcome_id ?? 'legacy-'.$this->getKey();
    }

    /** The receipt shown to the operator, including one disputed by another invoice. */
    public function observedUploadIndex(): ?string
    {
        return $this->upload_index ?? $this->conflicting_upload_index;
    }

    public function canAcceptIndeterminateResend(): bool
    {
        return $this->parkedAttemptId() !== null && in_array($this->upload_index_origin, [null, self::INDEX_RECEIPT], true);
    }

    /** Whether ANAF supplied the current number for this transmission. */
    public function hasCurrentReceipt(): bool
    {
        return $this->upload_index !== null && in_array($this->upload_index_origin, [self::INDEX_RECEIPT, self::INDEX_RECOVERED], true);
    }

    public function isFilingHeld(): bool
    {
        return $this->conflicting_upload_index !== null;
    }

    public function disputedIssuerCui(): ?string
    {
        return $this->isFilingHeld() ? ($this->disputed_issuer_cui ?? $this->token?->cui) : null;
    }

    /** @return Collection<int, EfacturaUpload> */
    public function relatedDisputedUploads(): Collection
    {
        if (!$this->isFilingHeld()) {
            return new Collection;
        }

        $references = $this->getConnection()->table('efactura_filing_references')
            ->where('issuer_cui', $this->disputedIssuerCui())->where('disputed', true);

        return self::query()->with('token')
            ->whereIn('id', $references->select('upload_id')->where('upload_index', $this->conflicting_upload_index))
            ->orderBy('id')->get();
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', UploadStatus::Pending);
    }

    /**
     * Pending uploads whose next try is due (next_poll_at null or past). A dispatch leases the
     * row by writing next_poll_at, and a retry writes when it is due again, so a row a job is
     * on, or one waiting out a rate limit, is not taken twice.
     */
    public function scopeAwaitingDispatch(Builder $query): Builder
    {
        return $query->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index')
            ->where('status', UploadStatus::Pending)
            ->where(fn (Builder $due) => $due->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()));
    }

    public function scopeProcessing(Builder $query): Builder
    {
        return $query->whereIn('status', [UploadStatus::Uploading, UploadStatus::Processing]);
    }

    /**
     * Processing uploads with an index whose next status read is due (next_poll_at null or past).
     */
    public function scopeNeedsStatusCheck(Builder $query): Builder
    {
        return $query->whereNull('conflicting_upload_index')->where('status', UploadStatus::Processing)
            ->whereNotNull('upload_index')
            ->where(fn (Builder $due) => $due->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()));
    }

    /**
     * Completed or Failed uploads with a download id and no stored response whose next
     * download try is due. Once the upload is Completed or Failed, next_poll_at holds that
     * try: each one backs off from an hour to a day. Only within the 60 days ANAF keeps the
     * archive.
     */
    public function scopeNeedsResponseDownload(Builder $query): Builder
    {
        return $query->whereNull('conflicting_upload_index')->whereIn('status', [UploadStatus::Completed, UploadStatus::Failed])
            ->whereNotNull('download_id')
            ->whereNull('response_path')
            ->where(fn (Builder $due) => $due->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()))
            ->where('processed_at', '>=', now()->subSeconds(60 * 86400));
    }

    public function scopeForToken(Builder $query, EfacturaToken $token): Builder
    {
        return $query->where('efactura_token_id', $token->id);
    }
}
