<?php

/*
 * This file is part of the Laravel e-Factura package.
 *
 * (c) BEE-CODED <dev.ttl@beecoded.ro>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BeeCoded\EFactura\Console\Commands;

use BeeCoded\EFactura\Console\Concerns\ReadsEfacturaInput;
use BeeCoded\EFactura\Exceptions\PipelineTablesDisabledException;
use BeeCoded\EFactura\Models\EfacturaUpload;
use BeeCoded\EFactura\Services\UploadService;
use BeeCoded\EFacturaSdk\Support\DateHelper;
use Illuminate\Console\Command;

/**
 * The human resolution path for uploads whose delivery to ANAF is unknown.
 *
 * An upload is parked as Failed/indeterminate when its worker died around the POST
 * (job timeout, SIGKILL), when the transport failed ambiguously (5xx, connection
 * loss), when ANAF's upload answer said nothing usable, or when its status check gave
 * no verdict. Getting it wrong is a legal problem in both directions: re-sending
 * double-files the invoice, writing it off leaves a legally-required filing undone.
 *
 * A row parked by a status check keeps the index_incarcare ANAF issued, and ANAF
 * decides an upload's outcome under its index: such a row is resolved as filed (its
 * status is then checked again; under another index only after an interactive
 * confirmation), or as not filed only with --despite-index and an
 * interactive confirmation that SPV was checked under that index. A row parked before ANAF answered has no index, and ANAF's
 * message listing exposes no invoice number to match on — only id / cif /
 * data_creare / tip / detalii / id_solicitare.
 *
 * This is deliberately NOT automated: matching would mean downloading and parsing
 * every candidate ZIP in the window, spending ANAF quota to guess at a legal question.
 * So an operator checks, and this command applies their decision safely.
 *
 * Usage:
 *   php artisan efactura:reconcile                       # list what needs checking
 *   php artisan efactura:reconcile --filed=12 --index=5001130255
 *   php artisan efactura:reconcile --not-filed=12
 *   php artisan efactura:reconcile --not-filed=12 --despite-index   # asks for confirmation
 */
class EfacturaReconcileCommand extends Command
{
    use ReadsEfacturaInput;

    protected $signature = 'efactura:reconcile
                            {--filed= : Upload ID confirmed as FILED at ANAF (requires --index)}
                            {--index= : The index_incarcare ANAF assigned to the filed document}
                            {--not-filed= : Upload ID confirmed as NOT filed at ANAF (re-queues it; refused when it has an upload index)}
                            {--despite-index : With --not-filed: you checked SPV under its upload index and the invoice is not there (asks to confirm)}';

    protected $description = 'List and resolve e-Factura uploads whose delivery to ANAF is indeterminate';

    public function handle(UploadService $uploadService): int
    {
        PipelineTablesDisabledException::throwIfDisabled();

        if (!config('efactura.enabled')) {
            $this->error('e-Factura is disabled.');

            return self::FAILURE;
        }

        if ($this->given('filed') !== null) {
            return $this->resolveAsFiled($uploadService);
        }

        if ($this->given('not-filed') !== null) {
            return $this->resolveAsNotFiled($uploadService);
        }

        return $this->listPending($uploadService);
    }

    private function listPending(UploadService $uploadService): int
    {
        $uploads = $uploadService->awaitingReconciliation();

        if ($uploads->isEmpty()) {
            $this->info('No uploads are awaiting reconciliation.');

            return self::SUCCESS;
        }

        [$held, $uploads] = $uploads->partition(fn (EfacturaUpload $row) => $row->isFilingHeld() || $row->earlier_upload_index !== null);
        if ($held->isNotEmpty()) {
            $this->warn('Support review required: disputed or multiple filings. No CLI reconciliation or resend is permitted.');
            $this->table(['ID', 'Original CUI', 'Model', 'Model ID', 'Disputed reference', 'Earlier receipt', 'Current reference'],
                $held->map(fn (EfacturaUpload $row) => [
                    $row->id, $row->disputedIssuerCui() ?? $row->token?->cui, class_basename($row->uploadable_type),
                    $row->uploadable_id, $row->conflicting_upload_index, $row->earlier_upload_index, $row->upload_index,
                ])->all());
            $this->line('Preserve the filing references and private files. Finance should verify the documents in SPV and contact support.');
            if ($uploads->isEmpty()) {
                return self::SUCCESS;
            }
        }

        $this->warn("{$uploads->count()} upload(s) have an UNKNOWN delivery status at ANAF.");
        $this->newLine();

        $this->table(
            ['ID', 'CUI', 'Model', 'Model ID', 'Upload index', 'Uploaded at', 'Parked at', 'XML'],
            $uploads->map(fn (EfacturaUpload $upload) => [
                $upload->id,
                $upload->token->cui,
                class_basename($upload->uploadable_type),
                $upload->uploadable_id,
                $upload->observedUploadIndex() ?? '—',
                // In Romanian time with its zone, as SPV shows it; processed_at is when it was parked.
                $upload->uploaded_at?->copy()->setTimezone(DateHelper::ANAF_TIMEZONE)->format('Y-m-d H:i:s T') ?? '—',
                $upload->processed_at?->copy()->setTimezone(DateHelper::ANAF_TIMEZONE)->format('Y-m-d H:i:s T') ?? '—',
                $upload->xml_path ?? '—',
            ])->all()
        );

        $this->newLine();
        $this->line('An upload WITH an upload index was taken in by ANAF under that index: look it up');
        $this->line('in SPV, then resolve it as filed with that index. Only if it is not there under that');
        $this->line('index, resolve it as not filed with --despite-index (you are asked to confirm).');
        $this->line('For an upload WITHOUT one, check ANAF (SPV / listaMesajeFactura) around the parked');
        $this->line('time for a "FACTURA TRIMISA" message matching the invoice, then resolve it:');
        $this->newLine();
        $this->line('  Already filed:  php artisan efactura:reconcile --filed=<id> --index=<index_incarcare>');
        $this->line('  Not filed:      php artisan efactura:reconcile --not-filed=<id>   (without an upload index)');
        $this->line('  Not in SPV under its index: php artisan efactura:reconcile --not-filed=<id> --despite-index');
        $this->newLine();
        $this->comment('These uploads are never re-submitted automatically. Resolving as');
        $this->comment('"not filed" without checking risks DOUBLE-FILING a legal invoice.');

        return self::SUCCESS;
    }

    private function resolveAsFiled(UploadService $uploadService): int
    {
        $index = $this->option('index');

        if (($index ?? '') === '') {
            $this->error('--index is required with --filed: supply the index_incarcare ANAF assigned.');

            return self::FAILURE;
        }

        $upload = $this->findUpload((string) $this->given('filed'));

        if (!$upload) {
            return self::FAILURE;
        }
        if ($upload->isFilingHeld() || $upload->earlier_upload_index !== null) {
            return $this->notAwaiting($upload);
        }

        $index = trim((string) $index);
        $previousIndex = $upload->observedUploadIndex();

        // A row parked by a status check keeps the index ANAF issued; another one follows a different document.
        if ($previousIndex !== null && $previousIndex !== $index && (!$this->input->isInteractive() || !$this->confirm(
            "Upload {$upload->id} has ANAF upload index {$previousIndex}, not {$index}. Did you find this invoice in SPV under {$index}?"
        ))) {
            $this->error("Upload {$upload->id} was left as it is.");

            return self::FAILURE;
        }

        try {
            $resolved = $uploadService->resolveIndeterminateAsFiled($upload, $index);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (!$resolved) {
            return $this->notAwaiting($upload);
        }

        $this->info("Upload {$upload->id} marked as filed at ANAF with index {$index}.");
        $this->line('It has rejoined the normal status-check pipeline.');

        return self::SUCCESS;
    }

    private function resolveAsNotFiled(UploadService $uploadService): int
    {
        $upload = $this->findUpload((string) $this->given('not-filed'));

        if (!$upload) {
            return self::FAILURE;
        }

        if ($upload->isFilingHeld() || $upload->earlier_upload_index !== null) {
            return $this->notAwaiting($upload);
        }

        $despiteIndex = (bool) $this->option('despite-index');
        $previousIndex = $upload->observedUploadIndex();

        // No --force: an indexed row is never re-sent unattended (--no-interaction refuses).
        if ($despiteIndex && $previousIndex !== null && (!$this->input->isInteractive() || !$this->confirm(
            "Upload {$upload->id} has ANAF upload index {$previousIndex}. "
                .'Did you check SPV under that index and find the invoice is NOT there? If it is filed, it will be filed twice.'
        ))) {
            $this->error("Upload {$upload->id} was left as it is.");

            return self::FAILURE;
        }

        try {
            $resolved = $uploadService->resolveIndeterminateAsNotFiled($upload, $despiteIndex);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            // Resolving as filed returns it to Processing, which is also how its status is checked again.
            $this->line('Resolve it as filed with that index, which also has its ANAF status checked again:');
            $index = preg_match(UploadService::UPLOAD_INDEX_PATTERN, (string) $previousIndex) === 1 ? $previousIndex : '<index_incarcare as shown in SPV>';
            $this->line("  php artisan efactura:reconcile --filed={$upload->id} --index={$index}");
            $this->line("  php artisan efactura:status --upload={$upload->id}");
            $this->line('If you checked SPV under that index and the invoice is not there, re-queue it with:');
            $this->line("  php artisan efactura:reconcile --not-filed={$upload->id} --despite-index");

            return self::FAILURE;
        }

        if (!$resolved) {
            return $this->notAwaiting($upload);
        }

        $this->info("Upload {$upload->id} re-queued for upload.");

        return self::SUCCESS;
    }

    /** The row as it is now: the model was read before the resolution found it moved. */
    private function notAwaiting(EfacturaUpload $upload): int
    {
        $current = $upload->fresh() ?? $upload;

        if ($current->isFilingHeld() || $current->earlier_upload_index !== null) {
            $this->error("Upload {$upload->id} requires finance and support review; no CLI reconciliation is permitted.");

            return self::FAILURE;
        }
        if ($current->parkedAttemptId() !== null && $current->parkedAttemptId() !== $upload->parkedAttemptId()) {
            $this->error("Upload {$upload->id} changed since review; inspect the new parked attempt and confirm again.");

            return self::FAILURE;
        }
        $this->error("Upload {$upload->id} is not awaiting reconciliation (status: {$current->status->value}, reason: "
            .($current->failure_reason->value ?? 'none').', upload index: '.($current->upload_index ?? 'none').').');

        return self::FAILURE;
    }

    private function findUpload(string $id): ?EfacturaUpload
    {
        $upload = $this->uploadFor($id);

        if (!$upload) {
            $this->error("Upload {$id} not found.");
        }

        return $upload;
    }
}
