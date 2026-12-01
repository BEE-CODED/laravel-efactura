<?php

/*
 * This file is part of the Laravel e-Factura package.
 *
 * (c) BEE-CODED <dev.ttl@beecoded.ro>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BeeCoded\EFactura\Services;

use BeeCoded\EFactura\Contracts\EFacturaUploadableInterface;
use BeeCoded\EFactura\Enums\FailureReason;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Events\InvoiceFailed;
use BeeCoded\EFactura\Events\InvoiceRateLimited;
use BeeCoded\EFactura\Exceptions\DuplicateUploadException;
use BeeCoded\EFactura\Exceptions\PipelineTablesDisabledException;
use BeeCoded\EFactura\Jobs\ProcessSingleUpload;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Models\EfacturaUpload;
use BeeCoded\EFacturaSdk\Data\Invoice\UploadOptionsData;
use BeeCoded\EFacturaSdk\Enums\StandardType;
use BeeCoded\EFacturaSdk\Enums\UploadOutcomeKind;
use BeeCoded\EFacturaSdk\Enums\UploadOutcomeReason;
use BeeCoded\EFacturaSdk\Exceptions\ApiException;
use BeeCoded\EFacturaSdk\Exceptions\EFacturaException;
use BeeCoded\EFacturaSdk\Facades\UblBuilder;
use BeeCoded\EFacturaSdk\Services\RateLimiter;
use BeeCoded\EFacturaSdk\Support\UploadOutcome;
use BeeCoded\EFacturaSdk\Support\Validators\VatNumberValidator;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class UploadService
{
    /**
     * An ANAF upload index: digits only, as ANAF assigns them and the SDK polls them.
     */
    public const UPLOAD_INDEX_PATTERN = '/^[0-9]{1,64}$/D';

    /** Seconds before an upload that failed without being sent is tried again. */
    public const TRANSIENT_RETRY_DELAY = 30;

    /** Failures without a send that end an upload as Failed/abandoned. */
    public const MAX_TRANSIENT_ATTEMPTS = 5;

    /** Republish an unstarted delivery after five minutes, retaining its dispatch identity. */
    private const REDISPATCH_SECONDS = 300;

    /** A started preparation has the job's 120 seconds plus a margin to record its result. */
    private const PREPARATION_SECONDS = 180;

    public function __construct(
        protected TokenService $tokenService,
        private readonly RateLimiter $rateLimiter,
        private readonly FilingReferenceService $references = new FilingReferenceService,
    ) {}

    /**
     * Queue a model for e-Factura upload.
     *
     * Idempotent: a model has at most ONE upload record, matching the 1:1 morphOne
     * the trait exposes. See queueFor() for why.
     *
     * @throws PipelineTablesDisabledException
     * @throws \RuntimeException When the CUI has no active token
     * @throws \InvalidArgumentException When $options has a key other than standard, extern or
     *                                   self_billed, or an unknown standard
     * @throws DuplicateUploadException If the existing upload is indeterminate and must be
     *                                  reconciled first, is in flight or filed and is re-queued
     *                                  with different options, or kept changing while it was
     *                                  re-queued.
     */
    public function queueUpload(EFacturaUploadableInterface $model, ?array $options = null): EfacturaUpload
    {
        PipelineTablesDisabledException::throwIfDisabled();

        return $this->queueFor($model, $this->uploadAttributes($options ?? [], b2c: false));
    }

    /**
     * Queue a model for B2C e-Factura upload.
     *
     * @throws PipelineTablesDisabledException
     * @throws \RuntimeException When the CUI has no active token
     * @throws \InvalidArgumentException When $options has a key other than standard, extern or
     *                                   self_billed, or an unknown standard
     * @throws DuplicateUploadException If the existing upload is indeterminate and must be
     *                                  reconciled first, is in flight or filed and is re-queued
     *                                  with different options, or kept changing while it was
     *                                  re-queued.
     */
    public function queueB2CUpload(EFacturaUploadableInterface $model, ?array $options = null): EfacturaUpload
    {
        PipelineTablesDisabledException::throwIfDisabled();

        return $this->queueFor($model, $this->uploadAttributes($options ?? [], b2c: true));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException When $options has a key other than standard, extern or self_billed
     */
    private function uploadAttributes(array $options, bool $b2c): array
    {
        // A misspelt flag (is_extern, selfBilled) or one the queue cannot carry (executare) would file in another mode.
        $unknown = array_diff(array_keys($options), ['standard', 'extern', 'self_billed']);

        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown e-Factura upload option(s): '.implode(', ', $unknown).'. Use standard, extern and self_billed.');
        }

        return [
            'standard' => $options['standard'] ?? 'UBL',
            'is_extern' => $options['extern'] ?? false,
            'is_self_billed' => $options['self_billed'] ?? false,
            'is_b2c' => $b2c,
        ];
    }

    /**
     * Create — or safely reuse — the single upload record for a model.
     *
     * Previously this create()d unconditionally, so two calls for the same model (a
     * double-clicked button, an application-level retry) produced two Pending rows.
     * Each passed the per-row atomic claim independently, so BOTH were sent to ANAF
     * and the invoice was filed twice. The trait's morphOne could only ever see one
     * of them, which is what kept it invisible.
     *
     * The resulting rule, one row per (uploadable_type, uploadable_id):
     *
     *   - Pending                          → takes the requested options and the company's
     *     current token (atomic; a worker preparing the old ones loses its claim); its
     *     schedule is kept.
     *   - Uploading / Processing / Completed → returned; different options or another
     *     company's token throw. The filing is already in the pipeline or filed; queueing
     *     again would duplicate it.
     *   - Failed, other than indeterminate → reuse the row, reset to Pending. This is
     *     how re-upload after a failure stays possible without accumulating rows and
     *     without morphOne silently returning the stale one.
     *   - Failed, indeterminate            → refuse. It may ALREADY be filed; only a
     *     human who has checked ANAF may resolve it (efactura:reconcile).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws \RuntimeException When the CUI has no active token
     * @throws \InvalidArgumentException When $attributes['standard'] is not a StandardType value
     * @throws DuplicateUploadException
     */
    protected function queueFor(EFacturaUploadableInterface $model, array $attributes): EfacturaUpload
    {
        // Checked here, not when the job builds the document, where a typo would fail the invoice as invalid.
        $standard = $attributes['standard'] instanceof StandardType
            ? $attributes['standard']
            : StandardType::tryFrom((string) $attributes['standard']);

        if ($standard === null) {
            throw new \InvalidArgumentException("Unknown e-Factura standard '{$attributes['standard']}': use UBL, CN, CII or RASP.");
        }

        $attributes['standard'] = $standard->value;

        $cui = $model->getEfacturaCui();
        $token = $this->tokenService->getToken($cui);

        if (!$token) {
            throw new \RuntimeException("No active token found for CUI: {$cui}");
        }

        $existing = $this->findExistingUpload($model);

        if ($existing) {
            // A company transfer must lock its grants before any upload update, including a
            // morph alias correction inside the caller’s transaction.
            $existing = $this->reuseExistingUpload($existing, $token->id, $attributes);
            $type = $this->morphTypes($model)[0];

            // A row stored under the class name before the app added a morph map takes the alias, so morphOne finds it.
            if ($existing->uploadable_type !== $type) {
                EfacturaUpload::whereKey($existing->id)->where('uploadable_type', $existing->uploadable_type)->update(['uploadable_type' => $type]);
                $existing->refresh();
            }

            return $existing;
        }

        try {
            // withSavepointIfNeeded is what lets the recovery below survive a
            // caller's own transaction on Postgres. There, a failed statement
            // poisons the WHOLE transaction — every later query, including our
            // findExisting re-read, throws "current transaction is aborted". When
            // already inside a transaction this issues a SAVEPOINT and rolls back
            // only to it, leaving the caller's transaction usable; when not, it
            // runs the create() bare (no needless BEGIN, and the row an autocommit
            // race inserts is not swept into a transaction we then roll back).
            // This is exactly how Laravel's own createOrFirst() handles the race;
            // we cannot call that directly because our recovery is reuseExisting,
            // not a plain first(). MySQL and SQLite never poisoned, so this only
            // changes behaviour for the driver that did.
            return EfacturaUpload::query()->withSavepointIfNeeded(fn () => EfacturaUpload::create([
                'efactura_token_id' => $token->id,
                'uploadable_type' => $this->morphTypes($model)[0],
                'uploadable_id' => $model->getKey(),
                'status' => UploadStatus::Pending,
                ...$attributes,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            // Exactly the race the unique index exists for: a concurrent request inserted
            // the row between our existence check above and this create(). The index did
            // its job and prevented the duplicate ROW — but letting the violation escape
            // handed the LOSING request an unhandled QueryException (a 500), which the
            // documented contract never mentions ("idempotent, returns the existing
            // record"; @throws DuplicateUploadException only), so callers written to that
            // contract do not catch it.
            $winner = $this->findExistingUpload($model);
            if ($winner === null) {
                $winner = $this->findExistingUpload($model, currentRead: true);
                if ($winner === null) {
                    throw $e; // A different uniqueness constraint failed.
                }

                // InnoDB can retain the unique-key and destination FK locks after a failed
                // INSERT rolls back to its savepoint. This current read also locks the winner.
                // Restart the caller's snapshot before a transfer or recycle locks its grants.
                if ($winner->getConnection()->transactionLevel() > 0) {
                    $this->ensureFilingCanBeRequeued($winner);
                    if ($winner->isFailed() || ($winner->isPending() && $winner->efactura_token_id !== $token->id)) {
                        throw new DeadlockException("Concurrent admission of upload {$winner->id} requires a fresh transaction to lock its issuer grants.", 40001, $e);
                    }

                    // A no-op UPDATE cannot make the locked row visible to a snapshot refresh.
                    if ($winner->isPending() && $this->conflictingOptions($winner, $attributes) === []) {
                        return $winner;
                    }
                }
            }

            return $this->reuseExistingUpload($winner, $token->id, $attributes);
        }
    }

    /**
     * Rows stored before the app added a morph map carry the class name, so both forms
     * are looked up: missing one would insert a second row (the unique index sees two
     * different types) and file the invoice twice.
     */
    private function findExistingUpload(EFacturaUploadableInterface $model, bool $currentRead = false): ?EfacturaUpload
    {
        return EfacturaUpload::whereIn('uploadable_type', $this->morphTypes($model))
            ->where('uploadable_id', $model->getKey())->useWritePdo()
            // The caller's repeatable-read snapshot may predate the winning insert.
            ->when($currentRead, fn (Builder $row) => $row->lockForUpdate())
            ->first();
    }

    /**
     * The type morphOne() queries first (the morph map alias, or the class name), then the
     * class name.
     *
     * @return non-empty-list<string>
     */
    private function morphTypes(EFacturaUploadableInterface $model): array
    {
        $type = $model->getMorphClass();

        return array_values(array_unique([$type, $model::class]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws DuplicateUploadException
     */
    protected function reuseExistingUpload(
        EfacturaUpload $existing,
        int $tokenId,
        array $attributes,
    ): EfacturaUpload {
        return $this->reuseUpload($existing, $tokenId, $attributes, reread: false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  bool  $reread  Whether the row was already re-read after losing a race.
     *
     * @throws DuplicateUploadException
     */
    private function reuseUpload(EfacturaUpload $existing, int $tokenId, array $attributes, bool $reread): EfacturaUpload
    {
        $this->ensureFilingCanBeRequeued($existing);

        // Anything not failed is in flight, already filed, or waiting out a rate limit.
        // The row cannot be recycled — but the requested options must not be silently
        // DISCARDED either. Returning early here meant queueB2CUpload() on a model with a
        // Pending B2B row handed back the B2B row unchanged, with no signal whatsoever,
        // and the invoice was then filed to ANAF in the wrong mode. Same for standard
        // (UBL vs CII), extern and self_billed.
        if (!$existing->isFailed()) {
            return $this->reuseInFlightUpload($existing, $tokenId, $attributes, $reread);
        }

        // A failed upload is provably not filed (indeterminate is excluded above), so
        // the row can be recycled for a fresh attempt. That holds because every other
        // reason is recorded only on proof: the document never left (pre-transmission,
        // rate limit, configuration) or ANAF refused it (a 4xx, an explicit
        // ExecutionStatus=1 without an upload index, a rejected status poll). Any answer
        // that proves neither — 5xx, transport loss, an unreadable 2xx body, an index or
        // status that cannot be used — is recorded Indeterminate by transmit().
        //
        // Guarded on the state just read: a worker may re-drive or re-classify the row in
        // between, and resetting an in-flight row to Pending would file it twice.
        $recycled = $existing->getConnection()->transaction(function () use ($existing, $attributes, $tokenId) {
            // Recycling old evidence and receipt assignment serialize under the same issuer.
            // A company change also takes the destination grant before touching its upload FK.
            $grants = EfacturaToken::whereKey([$existing->efactura_token_id, $tokenId])
                ->orderBy('id')->lockForUpdate()->get(['id', 'cui'])->keyBy('id');
            $original = $grants->get($existing->efactura_token_id);
            if ($original === null || !$grants->has($tokenId)) {
                return false;
            }
            $guard = EfacturaUpload::whereKey($existing->id)
                ->where('efactura_token_id', $original->id)->where('status', UploadStatus::Failed)
                ->where('failure_reason', $existing->failure_reason)
                ->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index');
            $current = (clone $guard)->lockForUpdate()->first();
            if ($current === null) {
                return false;
            }
            $this->references->retain($current, 'recycled', $original->cui);

            return $guard->update([
                'efactura_token_id' => $tokenId,
                'status' => UploadStatus::Pending,
                'upload_index_origin' => null,
                'conflicting_upload_index' => null,
                'failure_reason' => null,
                'errors' => null,
                'upload_index' => null,
                'xml_disk' => null,
                'xml_path' => null,
                'download_id' => null,
                'response_path' => null,
                'response_disk' => null,
                'response_verification' => null,
                'uploaded_at' => null,
                'processed_at' => null,
                'response_attempts' => 0,
                'response_failed_at' => null,
                'status_failures' => 0,
                'dispatch_id' => null,
                'preparation_owner' => null,
                'next_poll_at' => null,
                ...$attributes,
            ]) > 0;
        });

        if (!$recycled) {
            if ($reread) {
                throw new DuplicateUploadException(
                    "Upload {$existing->id} kept changing while it was being re-queued; queue it again.",
                    $existing->refresh(),
                );
            }

            // Decide again on what the row is now: in flight, indeterminate, or failed anew.
            return $this->reuseUpload($existing->refresh(), $tokenId, $attributes, reread: true);
        }

        return $existing->refresh();
    }

    private function ensureFilingCanBeRequeued(EfacturaUpload $existing): void
    {
        if ($existing->isFilingHeld() || $existing->earlier_upload_index !== null) {
            throw new DuplicateUploadException("Upload {$existing->id} has disputed or multiple filing references; contact support.", $existing);
        }
        if ($existing->failure_reason?->needsReconciliation()) {
            throw DuplicateUploadException::indeterminate($existing);
        }
    }

    /**
     * Re-queue a model whose upload is already in the pipeline or already filed.
     *
     * A PENDING row has not been transmitted, so new options are simply applied — that is
     * the ordinary "queue it again, this time as B2C" case, and the only outcome that
     * neither lies nor files in the wrong mode.
     *
     * Once the row is Uploading/Processing/Completed, its options are a FACT about what
     * was put on the wire. Rewriting them would make the row misdescribe the filing;
     * ignoring them would file in the wrong mode. Both are wrong, so this refuses loudly
     * and leaves the decision to the caller.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws DuplicateUploadException
     */
    private function reuseInFlightUpload(EfacturaUpload $existing, int $tokenId, array $attributes, bool $reread): EfacturaUpload
    {
        $attributes = [...$attributes, 'efactura_token_id' => $tokenId];

        if ($existing->isPending()) {
            $originalToken = $existing->efactura_token_id;
            if ($originalToken === $tokenId) {
                $applied = $this->updatePendingOptions($existing, $attributes);
            } else {
                $applied = $existing->getConnection()->transaction(function () use ($existing, $originalToken, $tokenId, $attributes) {
                    // Updating the upload FK would otherwise take the upload before its
                    // destination grant, inverting the order used to assign a filing reference.
                    $grants = EfacturaToken::whereKey([$originalToken, $tokenId])->orderBy('id')->lockForUpdate()->get(['id']);

                    return $grants->count() === 2 && $this->updatePendingOptions($existing, $attributes);
                }, attempts: 3);
            }

            if ($applied) {
                return $existing->refresh();
            }

            // Lost the race: in flight or failed now.
            $existing->refresh();

            // Failed meanwhile (its job refused the old data): decide again, as for a row read as Failed.
            if ($existing->isFailed() || $existing->isFilingHeld() || $existing->earlier_upload_index !== null
                || (!$reread && $existing->isPending() && $existing->efactura_token_id !== $originalToken)) {
                return $this->reuseUpload($existing, $tokenId, $attributes, reread: true);
            }
        }

        $conflicts = $this->conflictingOptions($existing, $attributes);

        if ($conflicts !== []) {
            throw new DuplicateUploadException(
                "Cannot re-queue upload {$existing->id} with different options ("
                    .implode(', ', $conflicts).'): it is already '.$existing->status->value
                    .', so those options describe what has already been sent to ANAF. '
                    .'Resolve the existing upload before queueing it differently.',
                $existing,
            );
        }

        return $existing;
    }

    /** @param array<string, mixed> $attributes */
    private function updatePendingOptions(EfacturaUpload $existing, array $attributes): bool
    {
        $pending = EfacturaUpload::whereKey($existing->id)->pending()->where('efactura_token_id', $existing->efactura_token_id)
            ->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index');
        if ((clone $pending)
            ->where(fn (Builder $row) => $row->whereNull('preparation_owner')->orWhere(fn (Builder $same) => $same->where($attributes)))
            ->update($attributes) > 0) {
            return true;
        }

        // A worker preparing different options must lose every outcome, including a local validation failure.
        return $pending->whereNotNull('preparation_owner')
            ->where(function (Builder $row) use ($attributes): void {
                foreach ($attributes as $field => $value) {
                    $row->orWhere($field, '!=', $value);
                }
            })
            ->update([...$attributes, 'preparation_owner' => null, 'dispatch_id' => null, 'next_poll_at' => null]) > 0;
    }

    /**
     * Which requested options differ from the ones the existing row carries.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<int, string>
     */
    private function conflictingOptions(EfacturaUpload $existing, array $attributes): array
    {
        $conflicts = [];

        foreach ($attributes as $key => $value) {
            if ($existing->getAttribute($key) != $value) {
                $conflicts[] = $key;
            }
        }

        return $conflicts;
    }

    /**
     * Process a single upload.
     *
     * PHASE 1 (preparation) deliberately runs while the row is still PENDING, and only
     * PHASE 2 claims it into Uploading. The claim used to come first, so ~45 lines of
     * preparation — toEfacturaData(), generateInvoiceXml(), Storage::put() — ran with the
     * row already marked as in-flight. An OOM while building the UBL therefore stranded it
     * in Uploading, and SweepStaleUploads parked it Indeterminate 30 minutes later, telling
     * an operator to reconcile a document that provably never left this process.
     *
     * Uploading now means what parkStrandedUploadAsIndeterminate()'s docblock has always
     * claimed it means: set immediately before the document goes to ANAF, and never for
     * code that cannot transmit.
     *
     * The row owns its retry schedule: a run without a lease works the row only when its
     * next_poll_at is due, and a run with one (a dispatched ProcessSingleUpload) only while
     * the row still holds that lease. Every outcome that is not final writes when the row is
     * due again.
     *
     * @param  string|null  $lease  The next_poll_at dispatchPendingUploads() reserved the row with.
     */
    public function processUpload(EfacturaUpload $upload, ?string $lease = null): void
    {
        PipelineTablesDisabledException::throwIfDisabled();
        if ($lease === null) {
            // Inline processing has no broker or batch dispatcher to recover the preceding run.
            $this->recoverExpiredPreparation($upload);
        }
        $owner = $lease === null ? (string) Str::uuid() : $this->timestampOwner($upload, $lease);
        $this->processDelivery($upload, $lease, null, $owner);
    }

    /** Pair a direct 4.1 processUpload()/jobFailed() call using its explicit timestamp. */
    private function timestampOwner(EfacturaUpload $upload, string $lease): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, "efactura:{$upload->getKey()}:{$lease}");
    }

    /** @internal A delivery may prepare the document once; only its own result can release or transmit it. */
    public function processDelivery(EfacturaUpload $upload, ?string $lease, ?string $dispatchId, string $owner): void
    {
        PipelineTablesDisabledException::throwIfDisabled();

        $ready = EfacturaUpload::whereKey($upload->getKey())->pending()->whereNull('preparation_owner')
            ->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index');
        if ($dispatchId !== null) {
            $ready->where('dispatch_id', $dispatchId);
        } elseif ($lease !== null) {
            // Callers of the public 4.1 API reserve and redeem an exact next_poll_at timestamp.
            $ready->where('next_poll_at', $lease);
        } else {
            $ready->awaitingDispatch();
        }

        // Redemption consumes the waiting dispatch. While preparing, its slot identifies
        // this acquisition, so a replayed UPDATE and a second run of the same queue payload
        // (which shares $owner) can be distinguished without starting another preparation.
        $acquisition = (string) Str::uuid();
        $ready->update([
            'preparation_owner' => $owner, 'dispatch_id' => $acquisition,
            'next_poll_at' => now()->addSeconds(self::PREPARATION_SECONDS),
        ]);
        $snapshot = $this->preparingRow($upload, $owner, $acquisition)->useWritePdo()->first();
        if (!$snapshot) {
            return;
        }
        $upload->setRawAttributes($snapshot->getAttributes(), true)->unsetRelations();
        $upload->setRelation('token', $upload->token()->useWritePdo()->first());

        if (!$upload->token) {
            Log::error('EFactura: Upload has no associated token', ['upload_id' => $upload->id]);
            $this->markUploadAsFailed($this->preparingRow($upload, $owner), $upload, ['No associated token found for upload'], FailureReason::Configuration);

            return;
        }

        // A paused grant would be refused before anything is sent: skip building the XML and
        // hand the lease back, so the first dispatch after the pause takes the row at once.
        if ($this->tokenService->refreshCooldownSeconds($upload->token) > 0) {
            Log::info('EFactura: The grant is paused, upload waits', ['upload_id' => $upload->id]);
            $this->retryLater($upload, $this->preparingRow($upload, $owner), false, null);

            return;
        }

        if ($this->rateLimiter->isEnabled()) {
            $quota = $this->rateLimiter->getRemainingQuota('global');

            if ($quota['remaining'] <= 0) {
                Log::info('EFactura: Rate limit quota exhausted, upload waits', [
                    'upload_id' => $upload->id,
                    'resets_in' => $quota['resetsIn'],
                ]);
                $this->retryLater($upload, $this->preparingRow($upload, $owner), false, FailureReason::RateLimited, waitSeconds: $quota['resetsIn']);

                return;
            }
        }

        // PHASE 1 — preparation. Everything here happens strictly BEFORE anything is
        // transmitted, so a failure proves nothing was filed. A broken invoice or a
        // broken model is the author's data problem: terminal, no point retrying. A
        // database error is transient.
        try {
            $model = $upload->uploadable()->useWritePdo()->first();

            if (!$model instanceof EFacturaUploadableInterface) {
                $this->markUploadAsFailed(
                    $this->preparingRow($upload, $owner),
                    $upload,
                    ['Uploadable model must implement EFacturaUploadableInterface'],
                    FailureReason::Configuration,
                );

                return;
            }

            $xml = $this->generateXml($model);
            $issuer = $upload->token->cui;
            // A self-billed document may be filed under the buyer's grant. Its consumer
            // chooses the filing party independently of the UBL supplier party.
            if (VatNumberValidator::canonical($model->getEfacturaCui()) !== $issuer) {
                throw new \InvalidArgumentException("The invoice filing CUI does not match the stored ANAF grant for CUI {$issuer}.");
            }

            $uploadOptions = new UploadOptionsData(
                standard: StandardType::from($upload->standard),
                extern: $upload->is_extern,
                selfBilled: $upload->is_self_billed,
            );
        } catch (\PDOException $e) {
            // A deadlock, timeout or lost connection while the model loads its data (a raw
            // PDOException as well as a QueryException): nothing was sent and it may clear.
            Log::warning('EFactura: Upload preparation hit a database error, will retry', [
                'upload_id' => $upload->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $this->retryLater($upload, $this->preparingRow($upload, $owner), false, FailureReason::Transient, $this->errorText($e));

            return;
        } catch (\Throwable $e) {
            Log::error('EFactura: Upload preparation failed', [
                'upload_id' => $upload->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            // The author's own data error: its message is what they need to fix it.
            $this->markUploadAsFailed($this->preparingRow($upload, $owner), $upload, [$e->getMessage()], FailureReason::Validation);

            return;
        }

        // Storage is not the invoice's fault: retried, not recorded as a rejection.
        try {
            $xmlDisk = config('efactura.storage.disk', 'local');
            $xmlPath = $this->storeXml($upload, $xml);
        } catch (\Throwable $e) {
            Log::error('EFactura: Upload XML could not be stored, will retry', [
                'upload_id' => $upload->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $this->retryLater($upload, $this->preparingRow($upload, $owner), false, FailureReason::Transient, $this->errorText($e));

            return;
        }

        // PHASE 2 — transmission. From here on, a failure's CLASSIFICATION depends on
        // whether it proves the document never entered ANAF's pipeline.
        try {
            $upload->setRelation('token', $upload->token()->useWritePdo()->first());
            $cooldown = $upload->token ? $this->tokenService->refreshCooldownSeconds($upload->token) : 0;
            if (!$upload->token || !$upload->token->is_active || $cooldown > 0) {
                $error = $cooldown > 0
                    ? "EFactura: the grant for CUI {$upload->token->cui} is paused for {$cooldown} more seconds."
                    : __('efactura::messages.local_failure', ['class' => 'RuntimeException']);
                $this->retryLater($upload, $this->preparingRow($upload, $owner), false, null, $error);
                $this->deleteUnsentXml($upload, $xmlDisk, $xmlPath);

                return;
            }

            $claimed = $this->claimForTransmission($upload, $xmlDisk, $xmlPath, $issuer, $owner, $lease);
        } catch (\Throwable $e) {
            // Kept while the row names it: a claim that committed before its error was reported.
            rescue(fn () => $this->deleteUnsentXml($upload, $xmlDisk, $xmlPath), report: false);

            throw $e;
        }

        if (!$claimed) {
            $this->deleteUnsentXml($upload, $xmlDisk, $xmlPath);
            // A re-queue changed the options or the company: give the lease back so the next dispatch reads them.
            $this->retryLater($upload, $this->preparingRow($upload, $owner), false, null);

            return;
        }

        $this->transmit($upload, $xml, $uploadOptions);
    }

    /**
     * Atomically claim a prepared upload for transmission.
     *
     * Only one process can win the Pending -> Uploading transition, and the winner is the
     * only one that transmits. Recording xml_path in the SAME statement keeps it a fact
     * about the document that was actually put on the wire, and clearing the previous
     * attempt's markers here is what keeps a re-driven row from carrying a stale
     * failure_reason into Processing/Completed. The claim is taken only with the options
     * this run read and is about to send.
     */
    private function claimForTransmission(EfacturaUpload $upload, string $xmlDisk, string $xmlPath, string $issuer, string $owner, ?string $lease): bool
    {
        $data = [
            'status' => UploadStatus::Uploading,
            'xml_path' => $xmlPath,
            'xml_disk' => $xmlDisk,
            'transmission_attempt_id' => (string) Str::uuid(),
            'failure_reason' => null,
            'errors' => null,
            // The lease that claimed it: an older job's failed() then leaves this attempt alone.
            'next_poll_at' => $lease,
        ];

        $claimed = $this->preparingRow($upload, $owner)
            // A re-queue that changed the options or the company's token while the document
            // was prepared makes the claim fail, and the next attempt reads them afresh.
            ->where('standard', $upload->standard)
            ->where('is_extern', $upload->is_extern)
            ->where('is_self_billed', $upload->is_self_billed)
            ->where('is_b2c', $upload->is_b2c)
            ->where('efactura_token_id', $upload->efactura_token_id)
            ->whereHas('token', fn (Builder $token) => $token->where('is_active', true)->where('cui', $issuer))
            ->update($data) > 0
            // Laravel re-runs a claim whose connection failed after its commit; the re-run matches
            // nothing. Only this run could have written this transmission attempt ID.
            || EfacturaUpload::whereKey($upload->getKey())->where('status', UploadStatus::Uploading)
                ->where('transmission_attempt_id', $data['transmission_attempt_id'])->useWritePdo()->exists();

        if (!$claimed) {
            return false;
        }

        // These are the row's values now: a model read earlier (e.g. while Failed) must not
        // let a later update() skip writing a status equal to the stale one.
        $upload->forceFill($data)->syncOriginalAttributes(array_keys($data));

        return true;
    }

    /** @return Builder<EfacturaUpload> */
    private function preparingRow(EfacturaUpload $upload, string $owner, ?string $acquisition = null): Builder
    {
        return EfacturaUpload::whereKey($upload->getKey())->pending()->where('preparation_owner', $owner)
            ->where('dispatch_id', $acquisition ?? $upload->dispatch_id)
            ->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index');
    }

    private function recoverExpiredPreparation(EfacturaUpload $upload): bool
    {
        $owner = $upload->preparation_owner;
        if ($owner === null) {
            return false;
        }

        return $this->retryLater($upload, $this->preparingRow($upload, $owner)->where('next_poll_at', '<=', now()), false,
            FailureReason::Transient, 'The upload worker stopped during preparation before anything was sent.');
    }

    /** The row while this run's attempt holds it in Uploading. */
    private function uploadingRow(EfacturaUpload $upload): Builder
    {
        return EfacturaUpload::whereKey($upload->getKey())
            ->where('status', UploadStatus::Uploading)->whereNull('conflicting_upload_index')
            ->where('xml_disk', $upload->xml_disk)
            ->where('xml_path', $upload->xml_path);
    }

    /**
     * The row of this run's attempt, Uploading or parked as Indeterminate meanwhile: ANAF's
     * answer is the truth about the document a sweep or failed() could only guess at.
     */
    private function attemptRow(EfacturaUpload $upload): Builder
    {
        return EfacturaUpload::whereKey($upload->getKey())->whereNull('conflicting_upload_index')
            ->whereNull('upload_index_origin')->where('transmission_attempt_id', $upload->transmission_attempt_id)
            ->where('xml_disk', $upload->xml_disk)
            ->where('xml_path', $upload->xml_path)
            ->where(fn (Builder $state) => $state->where('status', UploadStatus::Uploading)
                ->orWhere(fn (Builder $parked) => $parked
                    ->where('status', UploadStatus::Failed)
                    ->where('failure_reason', FailureReason::Indeterminate)));
    }

    /**
     * Send a prepared document to ANAF and classify the outcome.
     *
     * The SDK's UploadOutcome classifies the answer and whatever the upload call threw;
     * this method only maps its verdict onto the row. One thing is decided here first,
     * because UploadOutcome cannot know it: a failure that makes the grant unusable
     * (TokenService::isGrantFailure()) hands the claim back uncounted. See FailureReason
     * for why "retryable" is narrower than "transient-looking".
     *
     * - Refused (an ANAF 4xx other than 408/429, the SDK's own validation, ExecutionStatus=1
     *   without an index): final, recorded as validation.
     * - Not sent, rate limited (the SDK's pre-flight limiter or ANAF's 429): back to Pending
     *   until the wait is over, at least a minute.
     * - Not sent otherwise (a transport failure before anything was sent): counted, retried.
     * - Uncertain (a 5xx, a 408 timeout, an unreadable 2xx answer, an index that cannot be
     *   polled, a transport failure that may have delivered, anything unknown): ANAF may have
     *   filed it, so it is parked for reconciliation. Re-sending could DOUBLE-FILE a legal
     *   invoice.
     */
    protected function transmit(EfacturaUpload $upload, string $xml, UploadOptionsData $uploadOptions): void
    {
        // Flipped the moment the SDK client exists and the document is being handed to it.
        // Everything before that point — reading and decrypting the token, refreshing it,
        // building the client — provably precedes the HTTP request.
        $transmissionStarted = false;
        $response = null;
        $thrown = null;

        try {
            $response = $this->tokenService->executeWithClient(
                $upload->token,
                function ($client) use ($xml, $uploadOptions, $upload, &$transmissionStarted) {
                    $transmissionStarted = true;

                    if ($upload->is_b2c) {
                        return $client->uploadB2CDocument($xml, $uploadOptions);
                    }

                    return $client->uploadDocument($xml, $uploadOptions);
                }
            );

            $outcome = UploadOutcome::fromResponse($response);
        } catch (\Throwable $e) {
            if ($this->tokenService->isGrantFailure($e, $transmissionStarted)) {
                Log::warning('EFactura: The grant could not be used, upload waits', [
                    'upload_id' => $upload->id,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                $this->writeOutcome($upload, fn () => $this->retryLater($upload, $this->uploadingRow($upload), true, null, $this->errorText($e)));

                return;
            }

            $thrown = $e;
            $outcome = UploadOutcome::fromThrowable($e);
        }

        // ANAF assigns an upload index only to a document it received, so a usable index
        // means its outcome is decided under that index whatever ExecutionStatus says.
        if ($outcome->kind === UploadOutcomeKind::Accepted && $outcome->index !== null) {
            $this->markUploadAsProcessing($upload, $outcome->index);

            return;
        }

        if ($outcome->kind === UploadOutcomeKind::Refused) {
            $errors = $thrown !== null ? [$this->errorText($thrown)] : ($response->errors ?? ['Unknown error']);
            $this->writeOutcome($upload, fn () => $this->markUploadAsFailed($this->attemptRow($upload), $upload, $errors, FailureReason::Validation));

            return;
        }

        if ($thrown !== null && $outcome->kind === UploadOutcomeKind::NotSent) {
            $rateLimited = $outcome->reason === UploadOutcomeReason::RateLimited;

            Log::warning($rateLimited ? 'EFactura: Rate limit hit during upload' : 'EFactura: Upload was not sent, will retry', [
                'upload_id' => $upload->id,
                'reason' => $outcome->reason?->value,
                'retry_after' => $outcome->retryAfterSeconds,
                'exception' => $thrown::class,
                'error' => $thrown->getMessage(),
            ]);

            $this->writeOutcome($upload, fn () => $this->retryLater(
                $upload,
                $this->uploadingRow($upload),
                true,
                $rateLimited ? FailureReason::RateLimited : FailureReason::Transient,
                $this->errorText($thrown),
                $outcome->retryAfterSeconds ?? 0,
            ));

            return;
        }

        // Uncertain. The index ANAF returned is kept even when it cannot be polled: SPV is
        // searched by it.
        $index = $response?->indexIncarcare;

        // A failing log handler must not cost the write below that keeps the index.
        rescue(fn () => Log::error('EFactura: Upload outcome is unknown, parked for reconciliation', [
            'upload_id' => $upload->id,
            'upload_index' => $index,
            'exception' => $thrown !== null ? $thrown::class : null,
            'error' => $thrown?->getMessage(),
            'status_code' => $thrown instanceof ApiException ? $thrown->statusCode : null,
        ]), report: false);

        // The "outcome unknown" warning leads, so ANAF's text is never read as a rejection.
        $detail = $thrown !== null
            ? [$this->errorText($thrown)]
            : array_values(array_filter($response->errors ?? [], fn (string $error): bool => trim($error) !== ''));

        $parked = ['failure_outcome_id' => (string) Str::uuid()];
        if ($index !== null && $index !== '' && mb_strlen($index) <= 255) {
            $parked['upload_index'] = $index;
        }

        $this->writeOutcome($upload, fn () => $this->markUploadAsFailed(
            $this->uploadingRow($upload),
            $upload,
            [__($thrown !== null ? 'efactura::messages.upload_outcome_no_answer' : 'efactura::messages.upload_outcome_unknown'), ...$detail],
            FailureReason::Indeterminate,
            $parked,
        ));
    }

    /**
     * Run an outcome write once more if it throws (a deadlock, a lock timeout): unrecorded, the row
     * stays uploading and failed() parks a known outcome as unknown. The guards make a repeat after
     * a landed write a no-op.
     */
    private function writeOutcome(EfacturaUpload $upload, \Closure $write): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            rescue(fn () => Log::warning('EFactura: Could not record the upload outcome, writing it again', [
                'upload_id' => $upload->id,
                'exception' => $e::class,
            ]), report: false);

            $write();
        }
    }

    /**
     * Whether the row already holds $data: Laravel re-runs a write whose connection failed after
     * its commit, and the re-run matches nothing.
     *
     * @param  array<string, mixed>  $data
     */
    private function holds(EfacturaUpload $upload, array $data): bool
    {
        $row = rescue(fn () => EfacturaUpload::whereKey($upload->getKey())->useWritePdo()->first(), report: false);
        // Compared as cast, so a microsecond now() equals the stored second.
        $written = (new EfacturaUpload)->forceFill($data);

        return $row !== null && collect(array_keys($data))
            ->every(fn (string $column): bool => $row->getAttribute($column) == $written->getAttribute($column));
    }

    /**
     * Hand an upload that was not sent back to Pending, with when it is due again.
     *
     * $row is the guard this run holds the row by: preparingRow() before the claim, or
     * uploadingRow() after it ($attempt), when this attempt's XML is also released. A
     * write that does not land (another run moved the row) changes nothing and fires
     * nothing.
     *
     * - null reason: nothing counts against the row (a paused or unusable grant). Pending
     *   only gives the lease back; an attempt also records $error.
     * - RateLimited: due after the wait, at least a minute. Never abandoned for waiting.
     * - Transient: counted in status_failures, due after TRANSIENT_RETRY_DELAY; the
     *   MAX_TRANSIENT_ATTEMPTS-th ends the upload as Failed/abandoned.
     *
     * @return bool Whether the write landed.
     */
    private function retryLater(
        EfacturaUpload $upload,
        Builder $row,
        bool $attempt,
        ?FailureReason $reason,
        ?string $error = null,
        int $waitSeconds = 0,
    ): bool {
        $xmlPath = $upload->xml_path;
        $xmlDisk = $upload->xml_disk ?? config('efactura.storage.disk', 'local');
        $released = ['preparation_owner' => null, 'dispatch_id' => null, ...($attempt ? ['status' => UploadStatus::Pending, 'xml_path' => null, 'xml_disk' => null, 'failure_outcome_id' => (string) Str::uuid()] : [])];

        $data = [...$released, ...match ($reason) {
            null => ['next_poll_at' => null],
            FailureReason::RateLimited => ['failure_reason' => $reason, 'next_poll_at' => now()->addSeconds(max($waitSeconds, 60))],
            default => ['failure_reason' => $reason, 'next_poll_at' => now()->addSeconds(self::TRANSIENT_RETRY_DELAY)],
        }];

        if ($error !== null) {
            $data['errors'] = [$error];
        }

        if ($reason === FailureReason::Transient) {
            // The two guards exclude each other, so at most one of them lands. The count on a
            // Pending row never passes MAX - 1, so the final one writes MAX.
            if ($this->markUploadAsFailed(
                (clone $row)->where('status_failures', '>=', self::MAX_TRANSIENT_ATTEMPTS - 1),
                $upload,
                [$error ?? 'The upload failed '.self::MAX_TRANSIENT_ATTEMPTS.' times before it was sent.'],
                FailureReason::Abandoned,
                [
                    ...($attempt ? ['xml_path' => null, 'xml_disk' => null] : []),
                    'status_failures' => self::MAX_TRANSIENT_ATTEMPTS,
                ],
            )) {
                $this->deleteUnsentXml($upload, $xmlDisk, $attempt ? $xmlPath : null);

                return true;
            }

            $landed = $row->where('status_failures', '<', self::MAX_TRANSIENT_ATTEMPTS - 1)
                ->increment('status_failures', 1, $data) > 0;
        } else {
            $landed = $row->update($data) > 0;
        }

        // Only an attempt fires or deletes anything, so only its lost acknowledgement matters.
        if (!$landed && !($attempt && $this->holds($upload, $data))) {
            return false;
        }

        $upload->forceFill($data)->syncOriginalAttributes(array_keys($data));

        if ($attempt) {
            $this->deleteUnsentXml($upload, $xmlDisk, $xmlPath);
        }

        // Only a refusal of this attempt is announced: the quota pre-check sent nothing.
        if ($attempt && $reason === FailureReason::RateLimited) {
            rescue(fn () => event(new InvoiceRateLimited($upload, [$error], $waitSeconds > 0 ? $waitSeconds : null)));
        }

        return true;
    }

    /**
     * The text a row or an event may show for a failure: an SDK exception's own message,
     * otherwise only the class, since a database or storage message can carry SQL or data.
     */
    private function errorText(\Throwable $e): string
    {
        return $e instanceof EFacturaException
            ? $e->getMessage()
            : __('efactura::messages.local_failure', ['class' => class_basename($e)]);
    }

    /**
     * Delete the XML file of an attempt that was not sent: every re-drive stores a new one,
     * so a rate-limited row would otherwise leave one file per minute behind.
     *
     * Kept while the row names it: that row's claim committed, and failed() parks it.
     */
    private function deleteUnsentXml(EfacturaUpload $upload, string $disk, ?string $path): void
    {
        // A failed read keeps the file.
        if ($path === null || rescue(function () use ($upload, $disk, $path): bool {
            $current = EfacturaUpload::whereKey($upload->getKey())->useWritePdo()->first(['xml_path', 'xml_disk']);

            return ($current?->xml_path === $path && ($current->xml_disk ?? config('efactura.storage.disk', 'local')) === $disk)
                || $upload->getConnection()->table('efactura_filing_references')
                    ->where('upload_id', $upload->id)->where('xml_disk', $disk)->where('xml_path', $path)->useWritePdo()->exists();
        }, true, report: false)) {
            return;
        }

        rescue(fn () => Storage::disk($disk)->delete($path));
    }

    /**
     * Record the index ANAF assigned: the document is in ANAF's pipeline, and polling reads
     * its outcome. Clears any park written meanwhile.
     *
     * A failed write is tried once more and the index logged at critical level, since only
     * this write keeps it. A write that finds the row moved checks whether an earlier run of
     * it already landed (a lost connection after the commit).
     */
    private function markUploadAsProcessing(EfacturaUpload $upload, string $index): void
    {
        $data = [
            'status' => UploadStatus::Processing,
            'dispatch_id' => null,
            'preparation_owner' => null,
            'upload_index' => $index,
            'upload_index_origin' => EfacturaUpload::INDEX_RECEIPT,
            'conflicting_upload_index' => null,
            'uploaded_at' => now(),
            'status_failures' => 0,
            'next_poll_at' => null,
            'failure_reason' => null,
            'errors' => null,
            'processed_at' => null,
        ];

        $this->writeOutcome($upload, fn () => $this->references->assign($upload, $this->attemptRow($upload), $index, $data, receipt: true));
    }

    /**
     * Fail an upload for good, guarded by $row, and announce it.
     *
     * InvoiceFailed is reserved for outcomes the pipeline will not itself recover from, so
     * that consumers alerting on it are not woken by transient noise. A write that does not
     * land (another run moved the row) fires nothing.
     *
     * @param  array<int, string>  $errors
     * @param  array<string, mixed>  $also  Further columns written in the same statement.
     * @return bool Whether the write landed.
     */
    private function markUploadAsFailed(Builder $row, EfacturaUpload $upload, array $errors, FailureReason $reason, array $also = []): bool
    {
        if ($reason->isRetryable()) {
            throw new \LogicException("A {$reason->value} upload is retried, not failed: use retryLater().");
        }

        $data = [
            'status' => UploadStatus::Failed,
            'failure_reason' => $reason,
            'failure_outcome_id' => (string) Str::uuid(),
            'dispatch_id' => null,
            'preparation_owner' => null,
            'next_poll_at' => null,
            'errors' => $errors,
            'processed_at' => now(),
            ...$also,
        ];

        if ($row->update($data) === 0 && !$this->holds($upload, $data)) {
            return false;
        }

        $upload->forceFill($data)->syncOriginalAttributes(array_keys($data));
        $upload->getConnection()->afterCommit(fn () => rescue(fn () => event(new InvoiceFailed($upload, $errors))));

        return true;
    }

    /**
     * The upload job failed: it threw, or the queue gave up on it.
     *
     * An Uploading row may have reached ANAF, so it is parked for reconciliation, never sent
     * again. A Pending row sent nothing, so it counts as one transient attempt. Both are
     * guarded by the legacy timestamp, so a callback after a recorded outcome counts
     * nothing more, and an older job never parks the attempt a newer job's lease claimed.
     *
     * A redelivered copy (MaxAttemptsExceededException, not a timeout) means the first run's
     * worker died: its Uploading row is left to SweepStaleUploads, and its Pending row counts
     * the try while it still holds the job's lease, so a worker that dies preparing the same
     * document every time ends the upload instead of being dispatched again forever.
     */
    public function jobFailed(EfacturaUpload $upload, ?string $lease, \Throwable $e): void
    {
        if ($lease !== null) {
            $owner = $this->timestampOwner($upload, $lease);
            if (EfacturaUpload::whereKey($upload->getKey())->where('preparation_owner', $owner)->useWritePdo()->exists()) {
                $this->deliveryFailed($upload, $owner, $e);

                return;
            }
        }
        // Historical callback API: it can also act on a legacy row with no new delivery owner.
        $legacy = EfacturaUpload::whereKey($upload->getKey())->whereNull('conflicting_upload_index')->whereNull('preparation_owner')->whereNull('dispatch_id');
        $pending = (clone $legacy)->pending();
        if ($lease !== null) {
            $legacy->where('next_poll_at', $lease);
            $pending->where('next_poll_at', $lease);
        } else {
            $pending->awaitingDispatch();
        }
        if ($e instanceof MaxAttemptsExceededException && !$e instanceof TimeoutExceededException) {
            if ($lease !== null) {
                $this->retryLater($upload, $pending, false, FailureReason::Transient, 'The upload job stopped before it recorded an outcome.');
            }

            return;
        }
        $this->recordDeliveryFailure($upload, $legacy, $pending, $e);
    }

    /** @internal A duplicate reservation does not prove that the original worker has stopped. */
    public function deliveryFailed(EfacturaUpload $upload, string $owner, \Throwable $e): void
    {
        if ($e instanceof MaxAttemptsExceededException && !$e instanceof TimeoutExceededException) {
            return;
        }

        $row = EfacturaUpload::whereKey($upload->getKey())->whereNull('conflicting_upload_index')->where('preparation_owner', $owner);
        $this->recordDeliveryFailure($upload, $row, (clone $row)->pending(), $e);
    }

    private function recordDeliveryFailure(EfacturaUpload $upload, Builder $row, Builder $pending, \Throwable $e): void
    {
        Log::error('EFactura: Upload job failed', ['upload_id' => $upload->id, 'exception' => $e::class, 'error' => $e->getMessage()]);
        if (!$this->parkUploadingRow($upload, 'Upload job died mid-flight: '.$this->errorText($e), $row)) {
            $this->retryLater($upload, $pending, false, FailureReason::Transient, $this->errorText($e));
        }
    }

    /**
     * Park an upload stranded in Uploading as Failed/Indeterminate.
     *
     * "Uploading" is only ever set by processUpload()'s atomic claim, immediately before
     * the document goes to ANAF — the claim is taken AFTER the document has been prepared,
     * precisely so that this remains true and no preparation failure can be mistaken for a
     * document in flight. A row still sitting there means the worker died somewhere around
     * the POST — and we cannot tell from this side whether ANAF received the document. So
     * this deliberately does NOT return it to Pending: that would double-file a legal
     * invoice whenever the crash happened after delivery.
     *
     * The guard (WHERE status = uploading) makes this safe to call on any upload and
     * from concurrent sweepers: a row that has since reached a real terminal state is
     * left untouched.
     *
     * @return bool Whether this call is the one that parked the upload.
     */
    public function parkStrandedUploadAsIndeterminate(EfacturaUpload $upload, string $reason, ?string $lease = null): bool
    {
        $row = $this->observedTransmission($upload)
            ->when($lease !== null, fn (Builder $row) => $row->where('next_poll_at', $lease));

        return $this->parkUploadingRow($upload, $reason, $row);
    }

    /** @return Builder<EfacturaUpload> */
    private function observedTransmission(EfacturaUpload $upload): Builder
    {
        return EfacturaUpload::whereKey($upload->getKey())
            ->where('transmission_attempt_id', $upload->transmission_attempt_id)
            ->where('xml_disk', $upload->xml_disk)->where('xml_path', $upload->xml_path);
    }

    private function parkUploadingRow(EfacturaUpload $upload, string $reason, Builder $row): bool
    {
        $data = [
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Indeterminate,
            'failure_outcome_id' => (string) Str::uuid(),
            'errors' => [
                $reason,
                'It is UNKNOWN whether ANAF received this document. It will NOT be '
                    .'re-submitted automatically. Reconcile against ANAF (efactura:reconcile) '
                    .'before resolving it either way.',
            ],
            'processed_at' => now(),
        ];

        $parked = $row->whereNull('conflicting_upload_index')->where('status', UploadStatus::Uploading)->update($data) > 0
            || $this->holds($upload, $data);

        if (!$parked) {
            return false;
        }

        Log::critical('EFactura: Upload stranded mid-flight, needs reconciliation', [
            'upload_id' => $upload->id,
            'reason' => $reason,
        ]);

        $upload->forceFill($data)->syncOriginalAttributes(array_keys($data));
        $upload->getConnection()->afterCommit(fn () => rescue(fn () => event(new InvoiceFailed($upload, $data['errors']))));

        return true;
    }

    /**
     * Every upload parked awaiting human reconciliation against ANAF.
     *
     * @return Collection<int, EfacturaUpload>
     */
    public function awaitingReconciliation(): Collection
    {
        return EfacturaUpload::where(fn (Builder $pending) => $pending->where('status', UploadStatus::Failed)
            ->where('failure_reason', FailureReason::Indeterminate))
            ->orWhereNotNull('conflicting_upload_index')->orWhereNotNull('earlier_upload_index')
            ->with('token')
            ->oldest()
            ->get();
    }

    /**
     * An operator checked ANAF and confirmed the document IS filed.
     *
     * Hands the upload back to the normal pipeline with the real index_incarcare, so
     * CheckUploadStatuses can carry it to Completed/Failed as usual. This is the only
     * way an indeterminate upload can rejoin the pipeline as already-sent — it must
     * never be inferred automatically.
     *
     * @return bool Whether the upload was actually awaiting reconciliation.
     *
     * @throws \InvalidArgumentException When the index is not an ANAF upload index (digits only).
     */
    public function resolveIndeterminateAsFiled(EfacturaUpload $upload, string $uploadIndex): bool
    {
        $attempt = $upload->parkedAttemptId();

        return $this->linkFiledIndex($upload, $uploadIndex, $this->parkedAttemptQuery($upload, $attempt ?? ''));
    }

    /** Link a verified ANAF index only while the reviewed parked outcome still holds. */
    public function resolveParkedAsFiled(EfacturaUpload $upload, string $attemptId, string $uploadIndex): bool
    {
        return $this->linkFiledIndex($upload, $uploadIndex, $this->parkedAttemptQuery($upload, $attemptId));
    }

    private function linkFiledIndex(EfacturaUpload $upload, string $uploadIndex, Builder $parked): bool
    {
        $uploadIndex = trim($uploadIndex);

        if (preg_match(self::UPLOAD_INDEX_PATTERN, $uploadIndex) !== 1) {
            throw new \InvalidArgumentException('The ANAF upload index must be 1 to 64 digits.');
        }

        $data = [
            'status' => UploadStatus::Processing,
            'failure_reason' => null,
            'errors' => null,
            'upload_index' => $uploadIndex,
            'upload_index_origin' => EfacturaUpload::INDEX_LINKED,
            'conflicting_upload_index' => null,
            'dispatch_id' => null,
            'preparation_owner' => null,
            'uploaded_at' => now(),
            'processed_at' => null,
            'status_failures' => 0,
            'next_poll_at' => null,
            // A parked row's response belonged to the outcome it was parked with; the
            // next status check records the download id for this index.
            'download_id' => null,
            'response_path' => null,
            'response_disk' => null,
            'response_verification' => null,
            'response_attempts' => 0,
            'response_failed_at' => null,
        ];

        return $this->references->assign($upload, $parked, $uploadIndex, $data, receipt: false);
    }

    /**
     * An operator checked ANAF and confirmed the document is NOT filed.
     *
     * Returns it to Pending so the ordinary upload path re-drives it. Safe only
     * because a human verified the absence — which is exactly why nothing automatic
     * is allowed to make this call.
     *
     * Refused by default for an upload that has an upload index: ANAF received that
     * document and decides its outcome under the index (filed, rejected, or not taken in),
     * so re-sending it could double-file the invoice. When ANAF keeps answering that index
     * with an error, an operator who checked SPV under it and did not find the invoice
     * opts in with $despiteIndex: the index is cleared, kept in `errors` and logged.
     *
     * @param  bool  $despiteIndex  The operator checked SPV under the upload index and the
     *                              invoice is not there.
     * @return bool Whether the upload was actually awaiting reconciliation.
     *
     * @throws \InvalidArgumentException When the parked upload has an ANAF upload index and
     *                                   $despiteIndex is false.
     */
    public function resolveIndeterminateAsNotFiled(EfacturaUpload $upload, bool $despiteIndex = false): bool
    {
        $attempt = $upload->parkedAttemptId();
        if ($attempt === null) {
            return false;
        }
        $indexed = $upload->observedUploadIndex();
        $guard = $this->parkedAttemptQuery($upload, $attempt)->where('upload_index', $upload->upload_index);
        if ($indexed !== null && !$despiteIndex) {
            if (!(clone $guard)->useWritePdo()->exists()) {
                return false;
            }
            throw new \InvalidArgumentException("Upload {$upload->id} has ANAF upload index {$indexed}: ANAF decides its outcome under that index, so it cannot be resolved as not filed.");
        }

        $note = $indexed === null ? null : "Resolved as not filed by an operator who checked SPV under ANAF upload index {$indexed}.";
        $resolved = $this->returnParkedToPending($upload, $guard, $note, 'absent');

        if ($resolved && $indexed !== null) {
            Log::warning('EFactura: Indexed indeterminate upload reconciled as not filed on the operator\'s word, re-queued', [
                'upload_id' => $upload->id,
                'upload_index' => $indexed,
            ]);
        } elseif ($resolved) {
            Log::info('EFactura: Indeterminate upload reconciled as not filed, re-queued', [
                'upload_id' => $upload->id,
            ]);
        }

        return $resolved;
    }

    /**
     * An operator accepts a possible duplicate filing. The caller authorizes the operator,
     * records the decision and snapshots the old XML/response references before this reset.
     */
    public function acceptIndeterminateResend(EfacturaUpload $upload, string $attemptId): bool
    {
        $parked = $this->parkedAttemptQuery($upload, $attemptId)
            ->where(fn (Builder $origin) => $origin->whereNull('upload_index_origin')
                ->orWhere('upload_index_origin', EfacturaUpload::INDEX_RECEIPT));
        $prior = (clone $parked)->useWritePdo()->first(['upload_index', 'conflicting_upload_index', 'xml_disk', 'xml_path', 'response_disk', 'response_path']);
        if (!$prior) {
            return false;
        }

        $note = 'ANAF receipt remains unknown. An operator accepted the risk of a duplicate filing and authorized resubmission.';
        if (($index = $prior->observedUploadIndex()) !== null) {
            $note .= " Previous ANAF upload index: {$index}.";
        }
        if (!$this->returnParkedToPending($upload, $parked, $note, 'resend')) {
            return false;
        }

        $upload->getConnection()->afterCommit(static fn () => Log::warning('EFactura: Operator accepted the risk of resending an indeterminate upload', [
            'upload_id' => $upload->getKey(),
            'parked_attempt' => $attemptId,
            'previous_index' => $prior->observedUploadIndex(),
            'previous_xml_disk' => $prior->xml_disk,
            'previous_response_disk' => $prior->response_disk,
            'previous_xml_path' => $prior->xml_path,
            'previous_response_path' => $prior->response_path,
        ]));

        return true;
    }

    /** @param Builder<EfacturaUpload> $parked */
    private function returnParkedToPending(EfacturaUpload $upload, Builder $parked, ?string $note, string $kind): bool
    {
        return $upload->getConnection()->transaction(function () use ($upload, $parked, $note, $kind) {
            $grant = EfacturaToken::whereKey($upload->efactura_token_id)->lockForUpdate()->first(['id', 'cui']);
            if ($grant === null) {
                return false;
            }
            $row = (clone $parked)->where('efactura_token_id', $grant->id)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $this->references->retain($row, $kind, $grant->cui);

            return $parked->update([
                'status' => UploadStatus::Pending,
                'failure_reason' => null,
                'errors' => $note === null ? null : [$note],
                'upload_index_origin' => null,
                'conflicting_upload_index' => null,
                'processed_at' => null,
                'upload_index' => null,
                'uploaded_at' => null,
                'xml_disk' => null,
                'xml_path' => null,
                'download_id' => null,
                'response_path' => null,
                'response_disk' => null,
                'response_verification' => null,
                'response_attempts' => 0,
                'response_failed_at' => null,
                'status_failures' => 0,
                'dispatch_id' => null,
                'preparation_owner' => null,
                'next_poll_at' => null,
            ]) > 0;
        });
    }

    /** @return Builder<EfacturaUpload> */
    private function parkedAttemptQuery(EfacturaUpload $upload, string $attemptId): Builder
    {
        $parked = $this->indeterminateQuery($upload);
        if ($attemptId === 'legacy-'.$upload->getKey()) {
            return $parked->whereNull('failure_outcome_id');
        }

        return Str::isUuid($attemptId)
            ? $parked->where('failure_outcome_id', $attemptId)
            : $parked->whereRaw('1 = 0');
    }

    /**
     * Guard shared by both resolutions: only ever act on a row that is still parked
     * as indeterminate, so a concurrent sweep or a stale operator decision cannot
     * overwrite a real outcome.
     */
    /** @return Builder<EfacturaUpload> */
    private function indeterminateQuery(EfacturaUpload $upload): Builder
    {
        return EfacturaUpload::where('id', $upload->id)
            ->whereNull('conflicting_upload_index')->whereNull('earlier_upload_index')
            ->where('status', UploadStatus::Failed)
            ->where('failure_reason', FailureReason::Indeterminate);
    }

    /**
     * Park every upload that has sat in Uploading past the staleness window.
     *
     * The safety net for crashes the queue never reports: a SIGKILL'd worker never
     * runs failed(), so nothing else would ever notice these rows.
     *
     * @return int How many uploads were parked.
     */
    public function sweepStaleUploads(int $staleAfterMinutes): int
    {
        $cutoff = now()->subMinutes($staleAfterMinutes);

        $swept = 0;
        foreach (EfacturaUpload::awaitingDispatch()->whereNotNull('preparation_owner')->lazyById() as $upload) {
            $this->recoverExpiredPreparation($upload);
        }

        // lazyById, not each(): each() pages by OFFSET, and every parked row leaves the
        // scope, so the next page would skip as many rows as this one parked.
        $stale = EfacturaUpload::whereNull('conflicting_upload_index')->where('status', UploadStatus::Uploading)
            ->where('updated_at', '<', $cutoff);

        foreach ($stale->lazyById() as $upload) {
            $parked = $this->parkUploadingRow(
                $upload,
                "Upload was stuck in the uploading state for over {$staleAfterMinutes} minutes; "
                    .'its worker died without reporting a failure.',
                $this->observedTransmission($upload)
                    ->where('updated_at', $upload->getRawOriginal('updated_at'))->where('updated_at', '<', $cutoff),
            );

            if ($parked) {
                $swept++;
            }
        }

        return $swept;
    }

    /**
     * Queue a ProcessSingleUpload for each of this grant's uploads that is due.
     *
     * A pending dispatch keeps its identity until a delivery starts and owns preparation.
     * Republish an unstarted dispatch after five minutes. Recover an expired started
     * preparation against its owner, independently of the queue reservation.
     *
     * The caller passes a usable grant (TokenService::usableTokens() or usableToken()): a
     * paused one's rows would only be handed back.
     *
     * Queues at most as many rows as the SDK's global quota has left. That is a cap per call,
     * not a reservation: each company's call reads the same count, so N companies due at once
     * can queue up to N times it. The job's own check and the SDK's checkGlobal() stay the
     * gate, and a job past the quota hands its row back for a later run.
     *
     * @return int How many uploads were dispatched.
     */
    public function dispatchPendingUploads(EfacturaToken $token): int
    {
        $dispatched = 0;
        // A row past the quota would only be leased, queued and handed back.
        $budget = $this->rateLimiter->isEnabled() ? $this->rateLimiter->getRemainingQuota('global')['remaining'] : PHP_INT_MAX;

        // lazyById, not each(): a row a worker takes (at once on the sync queue) leaves the
        // scope, and each()'s OFFSET pages would skip as many rows.
        foreach (EfacturaUpload::awaitingDispatch()->forToken($token)->lazyById() as $upload) {
            if ($dispatched >= $budget) {
                break;
            }

            if ($upload->preparation_owner !== null) {
                $this->recoverExpiredPreparation($upload);

                continue;
            }

            $dispatchId = $upload->dispatch_id ?? (string) Str::uuid();
            $lease = now()->addSeconds(self::REDISPATCH_SECONDS)->toDateTimeString();

            if (EfacturaUpload::whereKey($upload->id)->awaitingDispatch()
                ->whereNull('preparation_owner')->where('dispatch_id', $upload->dispatch_id)
                ->update(['dispatch_id' => $dispatchId, 'next_poll_at' => $lease]) > 0) {
                ProcessSingleUpload::dispatch($upload, $lease, $dispatchId);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /**
     * Generate XML from model.
     */
    public function generateXml(EFacturaUploadableInterface $model): string
    {
        $invoiceData = $model->toEfacturaData();

        return UblBuilder::generateInvoiceXml($invoiceData);
    }

    /**
     * Store XML file, under a name no other run of the row shares (two runs can store in
     * the same second).
     */
    protected function storeXml(EfacturaUpload $upload, string $xml): string
    {
        $disk = config('efactura.storage.disk', 'local');
        $basePath = config('efactura.storage.path', 'efactura');

        $filename = sprintf(
            '%s/uploads/%s/%s_%s_%s.xml',
            $basePath,
            $upload->token->cui,
            $upload->id,
            now()->format('Ymd_His'),
            Str::ulid(),
        );

        if (!Storage::disk($disk)->put($filename, $xml, 'private')) {
            throw new \RuntimeException("Could not store the upload XML at {$filename} on disk {$disk}");
        }

        return $filename;
    }
}
