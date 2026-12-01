<?php

declare(strict_types=1);

namespace BeeCoded\EFactura\Services;

use BeeCoded\EFactura\Enums\FailureReason;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Events\FilingAttributionChanged;
use BeeCoded\EFactura\Events\InvoiceUploaded;
use BeeCoded\EFactura\Exceptions\UploadIndexConflictException;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Models\EfacturaUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Serialize attribution under the issuer. No provider or object-store calls occur under these locks. */
final class FilingReferenceService
{
    /** Preserve the parked or definitive outcome before another decision clears its references. */
    public function retain(EfacturaUpload $row, string $kind, ?string $issuer = null): void
    {
        $issuer ??= $row->token?->cui;
        if ($issuer === null) {
            return;
        }

        $index = $row->upload_index ?? '';
        if ($kind === 'recycled' && $index === '' && $row->xml_path === null
            && $row->download_id === null && $row->response_path === null) {
            return;
        }

        // Preserve the genuine receipt by its transmission ID before replacing it. The
        // reviewed outcome may have its own, newer ID and additional archive evidence.
        if ($row->hasCurrentReceipt()) {
            $saved = $this->remember($row, $issuer, $index, 'receipt');
            if ($kind === 'recycled' && $saved) {
                return;
            }
        }
        $this->remember($row, $issuer, $index, $kind);
    }

    /** @param array<string,mixed> $values */
    public function assign(EfacturaUpload $source, Builder $candidate, string $index, array $values, bool $receipt): bool
    {
        return $source->getConnection()->transaction(function () use ($source, $candidate, $index, $values, $receipt): bool {
            $grant = EfacturaToken::whereKey($source->efactura_token_id)->lockForUpdate()->first(['id', 'cui']);
            if ($grant === null) {
                return false;
            }

            // Locking reads also see commits newer than an enclosing application's consistent snapshot.
            $history = $source->getConnection()->table('efactura_filing_references')
                ->where('issuer_cui', $grant->cui)->where('upload_index', $index);
            $previous = (clone $history)->lockForUpdate()->get(['upload_id', 'attempt_id', 'kind', 'disputed']);
            // Every managed hold stores its claimant under this original issuer and index
            // in the same transaction. That history follows the claimant across grant changes.
            // A released 4.1 upload can also own the current index without any history.
            $claimants = $previous->pluck('upload_id')->push($source->id)->unique()->all();
            $rows = EfacturaUpload::query()->whereKey($claimants)
                ->orWhere(fn (Builder $q) => $q->where('efactura_token_id', $grant->id)->where('upload_index', $index))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current = $rows->get($source->id);
            if ($current === null) {
                return false;
            }

            $ownsAttempt = (clone $candidate)->where('efactura_token_id', $grant->id)->lockForUpdate()->first(['id']) !== null;
            if (!$receipt && !$ownsAttempt) {
                return false;
            }

            if ($rows->count() > 1 && !$receipt) {
                $other = $rows->first(fn (EfacturaUpload $row) => $row->id !== $source->id);
                throw new UploadIndexConflictException("ANAF upload index {$index} already belongs to upload {$other->id} for this issuer.");
            }

            $sameReference = $current->efactura_token_id === $grant->id && $current->upload_index === $index
                && $this->attemptId($current) === $this->attemptId($source);
            $knownReceipt = ($sameReference && $current->hasCurrentReceipt())
                || $previous->contains(fn ($ref) => $ref->upload_id == $source->id
                    && $ref->kind === 'receipt' && $ref->attempt_id === $this->attemptId($source));
            if ($receipt && $knownReceipt
                && ($rows->count() === 1 || $previous->where('disputed', true)->pluck('upload_id')->unique()->count() === $rows->count())) {
                return false;
            }

            if (!$receipt) {
                $this->retain($current, 'reviewed', $grant->cui);
            }
            if ($rows->count() > 1) {
                $this->remember($source, $grant->cui, $index, 'receipt');
                foreach ($rows as $row) {
                    // Freeze the latest evidence for this issuer. If a claimant has moved to
                    // another grant, its original evidence is already in this issuer's history;
                    // the hold protects the other grant's current files on the upload itself.
                    if ($row->efactura_token_id === $grant->id && ($row->upload_index !== null
                        || $row->response_path !== null || $row->download_id !== null
                        || ($row->xml_path !== null && ($row->id !== $source->id || $this->attemptId($row) !== $this->attemptId($source))))) {
                        $this->remember($row, $grant->cui, $row->upload_index ?? '', 'at_dispute');
                    }
                    $changes = [];
                    if (!$row->isFilingHeld()) {
                        $changes = ['conflicting_upload_index' => $index, 'disputed_issuer_cui' => $grant->cui];
                    }
                    if ($row->id === $source->id && $row->status === UploadStatus::Uploading && $ownsAttempt) {
                        $changes += [
                            'status' => UploadStatus::Failed, 'failure_reason' => FailureReason::Indeterminate,
                            'failure_outcome_id' => (string) Str::uuid(), 'processed_at' => now(),
                            'dispatch_id' => null, 'preparation_owner' => null, 'next_poll_at' => null,
                        ];
                    }
                    if ($changes !== []) {
                        $row->forceFill($changes)->save();
                    }
                    $this->announce($row, new FilingAttributionChanged($row));
                }
                (clone $history)->update(['disputed' => true]);

                return false;
            }

            if ($receipt && $current->isFilingHeld()) {
                $this->remember($source, $grant->cui, $index, 'receipt');

                return false;
            }
            if ($receipt && !$ownsAttempt) {
                // A risk decision can return a park to Pending while the original HTTP call is
                // still in flight. Its old permission is revoked unless a successor claimed a POST.
                // A failed local preparation can leave the row Failed, still with the original
                // transmission ID. A verified reference takes precedence over that old worker.
                if ($current->transmission_attempt_id === $source->transmission_attempt_id
                    && $current->upload_index_origin === null && $current->upload_index === null
                    && $current->earlier_upload_index === null
                    && in_array($current->status, [UploadStatus::Pending, UploadStatus::Failed], true)) {
                    $values += $source->only(['efactura_token_id', 'transmission_attempt_id', 'xml_disk', 'xml_path',
                        'standard', 'is_extern', 'is_b2c', 'is_self_billed']);
                    $values['upload_index_origin'] = EfacturaUpload::INDEX_RECOVERED;
                    $this->remember($source, $grant->cui, $index, 'receipt');
                } else {
                    $this->remember($source, $grant->cui, $index, 'receipt');
                    if (!$sameReference) {
                        $current->forceFill(['earlier_upload_index' => $index])->save();
                        $this->announce($current, new FilingAttributionChanged($current));
                    }

                    return false;
                }
            }

            if ($receipt && $current->upload_index !== null && $current->upload_index !== $index) {
                // An inconclusive raw answer can be replaced by a usable receipt. Any verdict
                // or archive attached to the old reference must keep its original identity.
                $this->retain($current, 'replaced', $grant->cui);
                $values += ['download_id' => null, 'response_disk' => null, 'response_path' => null,
                    'response_verification' => null, 'response_attempts' => 0, 'response_failed_at' => null];
            }
            $current->forceFill($values)->save();
            if (!$receipt) {
                $this->remember($current, $grant->cui, $index, 'linked');
            }
            $source->forceFill($values)->syncOriginalAttributes(array_keys($values));
            $this->announce($current, new InvoiceUploaded($current));

            return true;
        }, attempts: 3);
    }

    private function announce(EfacturaUpload $row, object $event): void
    {
        $row->getConnection()->afterCommit(static fn () => rescue(static fn () => event($event)));
    }

    private function attemptId(EfacturaUpload $row): string
    {
        return $row->transmission_attempt_id ?? 'legacy-'.hash('sha256', $row->id.'|'.$row->xml_disk.'|'.$row->xml_path);
    }

    private function remember(EfacturaUpload $row, string $issuer, string $index, string $kind): bool
    {
        $references = $row->getConnection()->table('efactura_filing_references');
        $attempt = match ($kind) {
            'reviewed', 'resend', 'absent' => $row->failure_outcome_id ?? $this->attemptId($row),
            'recycled' => $row->transmission_attempt_id ?? $row->failure_outcome_id ?? $this->attemptId($row),
            default => $this->attemptId($row),
        };
        $key = ['upload_id' => $row->id, 'attempt_id' => $attempt, 'upload_index' => $index, 'kind' => $kind];
        if ((clone $references)->where($key)->lockForUpdate()->first(['id']) !== null) {
            return false;
        }

        $disk = config('efactura.storage.disk', 'local');

        return $references->insert($key + [
            'issuer_cui' => $issuer, 'status' => $row->status->value, 'failure_reason' => $row->failure_reason?->value,
            'download_id' => $row->download_id,
            'xml_disk' => $row->xml_path === null ? null : ($row->xml_disk ?? $disk), 'xml_path' => $row->xml_path,
            'response_disk' => $row->response_path === null ? null : ($row->response_disk ?? $disk),
            'response_path' => $row->response_path, 'response_verification' => $row->response_verification?->value,
            'created_at' => now(),
        ]);
    }
}
