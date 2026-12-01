<?php

use BeeCoded\EFactura\Enums\FailureReason;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Events\FilingAttributionChanged;
use BeeCoded\EFactura\Events\InvoiceUploaded;
use BeeCoded\EFactura\Exceptions\DuplicateUploadException;
use BeeCoded\EFactura\Exceptions\UploadIndexConflictException;
use BeeCoded\EFactura\Jobs\ProcessSingleUpload;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Models\EfacturaUpload;
use BeeCoded\EFactura\Services\DownloadService;
use BeeCoded\EFactura\Services\UploadService;
use BeeCoded\EFactura\Tests\Fixtures\SelfBilledInvoice;
use BeeCoded\EFactura\Tests\Fixtures\TestInvoice;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['efactura-sdk.rate_limits.enabled' => false, 'efactura-sdk.http.retry_times' => 1]);
    Storage::fake('original');
    Storage::fake('later');
    config(['efactura.storage.disk' => 'original']);
    $this->issuer = EfacturaToken::create([
        'cui' => '12345678', 'access_token' => 'access', 'refresh_token' => 'refresh',
        'expires_at' => now()->addHour(), 'is_active' => true,
    ]);
    $this->uploads = app(UploadService::class);
    $this->queueInvoice = fn (string $number, string $cui = '12345678') => $this->uploads->queueUpload(
        TestInvoice::create(['number' => $number, 'cui' => $cui, 'total' => 100]),
    );
    $this->runJob = fn (EfacturaUpload $upload) => app()->call([new ProcessSingleUpload($upload), 'handle']);
});

it('refuses the serialized supplier after the issuer changed since queueing', function () {
    Http::fake(['*/upload*' => Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '4711'])]);
    $upload = ($this->queueInvoice)('A-1');
    $upload->uploadable->update(['cui' => '87654321']);
    ($this->runJob)($upload);

    Http::assertNothingSent();
    expect($upload->fresh()->failure_reason)->toBe(FailureReason::Validation)
        ->and($upload->fresh()->xml_path)->toBeNull()
        ->and(Storage::disk('original')->allFiles())->toBe([]);

    $upload->uploadable->update(['cui' => $this->issuer->cui]);
    $this->uploads->queueUpload($upload->uploadable);
    expect(DB::table('efactura_filing_references')->where('upload_id', $upload->id)->count())->toBe(0);
    ($this->runJob)($upload->fresh());
    expect($upload->fresh()->upload_index)->toBe('4711');
    Http::assertSentCount(1);
});

it('keeps a conflicting provider receipt as evidence and prevents further filing activity on both invoices', function () {
    Event::fake([InvoiceUploaded::class]);
    $first = ($this->queueInvoice)('A-1');
    $second = ($this->queueInvoice)('A-2');
    Http::fake(['*/upload*' => Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '4811'])]);
    ($this->runJob)($first);
    ($this->runJob)($second);
    ($this->runJob)($second->fresh());

    Http::assertSentCount(2);
    expect($first->fresh()->status)->toBe(UploadStatus::Processing)
        ->and($first->fresh()->conflicting_upload_index)->toBe('4811')
        ->and($second->fresh()->failure_reason)->toBe(FailureReason::Indeterminate)
        ->and($second->fresh()->conflicting_upload_index)->toBe('4811')
        ->and($second->fresh()->upload_index)->toBeNull()
        ->and($second->fresh()->parkedAttemptId())->toBeNull()
        ->and(EfacturaUpload::needsStatusCheck()->pluck('id')->all())->toBe([]);
    $second->refresh();
    expect($second->xml_disk)->toBe('original');
    config(['efactura.storage.disk' => 'later']);
    expect(Storage::disk($second->xml_disk)->get($second->xml_path))->toContain('A-2');
    Event::assertDispatchedTimes(InvoiceUploaded::class, 1);
    expect($this->uploads->resolveIndeterminateAsNotFiled($second, true))->toBeFalse();
});

it('refuses a second assignment through both service contracts and the CLI while another issuer may use the same number', function () {
    $owner = ($this->queueInvoice)('A-1');
    $parked = ($this->queueInvoice)('A-2');
    EfacturaToken::create([
        'cui' => '87654321', 'access_token' => 'other', 'refresh_token' => 'refresh',
        'expires_at' => now()->addHour(), 'is_active' => true,
    ]);
    $other = ($this->queueInvoice)('B-1', '87654321');
    Http::fake(['*/upload*' => Http::sequence()->push(['ExecutionStatus' => '0', 'index_incarcare' => '4911'])->push('')->push('')]);
    foreach ([$owner, $parked, $other] as $upload) {
        ($this->runJob)($upload);
    }
    $before = $parked->fresh();
    expect(fn () => $this->uploads->resolveIndeterminateAsFiled($before, '4911'))->toThrow(UploadIndexConflictException::class)
        ->and(fn () => $this->uploads->resolveParkedAsFiled($before, $before->parkedAttemptId(), '4911'))->toThrow(UploadIndexConflictException::class);
    $this->artisan('efactura:reconcile', ['--filed' => $parked->id, '--index' => '4911'])->assertFailed();
    expect($before->fresh()->getAttributes())->toBe($before->getAttributes())
        ->and($this->uploads->resolveIndeterminateAsFiled($other->fresh(), '4911'))->toBeTrue()
        ->and($owner->fresh()->upload_index)->toBe('4911');
    Http::assertSentCount(3);
});

it('uses the consumer selected buyer grant to send a self-billed document', function () {
    EfacturaToken::create([
        'cui' => '87654321', 'access_token' => 'buyer', 'refresh_token' => 'refresh',
        'expires_at' => now()->addHour(), 'is_active' => true,
    ]);
    $invoice = SelfBilledInvoice::create([
        'number' => 'SB-1', 'cui' => '12345678', 'total' => 100,
    ]);
    $upload = $this->uploads->queueUpload($invoice, ['self_billed' => true]);
    Http::fake(['*/upload*' => Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '5701'])]);

    ($this->runJob)($upload);

    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);

        return $request->method() === 'POST' && $params['cif'] === '87654321'
            && $params['autofactura'] === 'DA' && str_contains($request->body(), '12345678')
            && str_contains($request->body(), '87654321');
    });
    expect($upload->fresh()->upload_index)->toBe('5701');
});

it('honours the original receipt on either side of the successor transmission claim', function (bool $alreadySent) {
    $upload = ($this->queueInvoice)('LATE-1');
    $posts = 0;
    Http::fake(function () use ($upload, $alreadySent, &$posts) {
        if (++$posts === 1) {
            $this->uploads->parkStrandedUploadAsIndeterminate($upload->fresh(), 'worker lost its response');
            $park = $upload->fresh();
            expect($this->uploads->acceptIndeterminateResend($park, $park->parkedAttemptId()))->toBeTrue();
            if ($alreadySent) {
                ($this->runJob)($upload->fresh());
            }

            return Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '5801']);
        }

        return Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '5802']);
    });
    ($this->runJob)($upload);
    ($this->runJob)($upload->fresh());
    $row = $upload->fresh();
    expect($row->upload_index)->toBe($alreadySent ? '5802' : '5801')
        ->and($row->earlier_upload_index)->toBe($alreadySent ? '5801' : null)
        ->and($posts)->toBe($alreadySent ? 2 : 1);
    $receipts = $row->getConnection()->table('efactura_filing_references')
        ->where('upload_id', $row->id)->where('kind', 'receipt')->get();
    expect($row->upload_index_origin)->toBe($alreadySent ? 'receipt' : 'recovered')
        ->and(Storage::disk($row->xml_disk)->get($row->xml_path))->toContain('LATE-1');
    // The returned original receipt is exceptional on either side of the successor claim.
    expect($receipts->pluck('upload_index')->all())->toBe(['5801']);
    foreach ($receipts as $receipt) {
        expect(Storage::disk($receipt->xml_disk)->get($receipt->xml_path))->toContain('LATE-1');
    }
})->with([false, true]);

it('refuses stale public filed and absent decisions after the same row parks again', function () {
    Http::fake(['*/upload*' => Http::response('')]);
    $row = ($this->queueInvoice)('STALE-1');
    ($this->runJob)($row);
    $reviewed = $row->fresh();
    expect($this->uploads->acceptIndeterminateResend($reviewed, $reviewed->parkedAttemptId()))->toBeTrue();
    ($this->runJob)($row->fresh());
    expect($this->uploads->resolveIndeterminateAsFiled($reviewed, '8801'))->toBeFalse()
        ->and($this->uploads->resolveIndeterminateAsNotFiled($reviewed, true))->toBeFalse()
        ->and($row->fresh()->parkedAttemptId())->not->toBe($reviewed->parkedAttemptId());
});

it('holds every claimant when a genuine receipt contradicts a manual link, and discovers them in the CLI', function () {
    Event::fake([FilingAttributionChanged::class]);
    Http::fake(['*/upload*' => Http::sequence()->push('')->push(['index_incarcare' => '6100'])->push(['index_incarcare' => '6100'])]);
    $first = ($this->queueInvoice)('D-1');
    $second = ($this->queueInvoice)('D-2');
    $third = ($this->queueInvoice)('D-3');
    ($this->runJob)($first);
    expect($this->uploads->resolveIndeterminateAsFiled($first->fresh(), '6100'))->toBeTrue();
    ($this->runJob)($second);
    ($this->runJob)($third);

    $ids = [$first->id, $second->id, $third->id];
    foreach ([$first, $second, $third] as $initial) {
        $row = $initial->fresh();
        expect($row->relatedDisputedUploads()->modelKeys())->toBe($ids)
            ->and($row->disputedIssuerCui())->toBe($this->issuer->cui);
        Event::assertDispatched(FilingAttributionChanged::class, fn ($event) => $event->upload->id === $row->id);
        expect(fn () => $this->uploads->queueUpload($row->uploadable))->toThrow(DuplicateUploadException::class);
    }
    $this->artisan('efactura:reconcile')->expectsOutputToContain('Support review required')->assertSuccessful();
    $this->artisan('efactura:reconcile', ['--not-filed' => $second->id, '--despite-index' => true])
        ->expectsOutputToContain('requires finance and support review')->assertFailed();
    Http::assertSentCount(3);
});

it('refuses the interactive CLI confirmation if another operator re-parks its reviewed snapshot', function (bool $filed) {
    $upload = ($this->queueInvoice)('CLI-1');
    Http::fake([
        '*/upload*' => Http::sequence()->push(['index_incarcare' => '6201'])->push(''),
        '*/stareMesaj*' => Http::response(['stare' => 'nok', 'index_incarcare' => '6201']),
    ]);
    ($this->runJob)($upload);
    app(DownloadService::class)->checkStatus($upload->fresh());
    $initial = $upload->fresh();
    expect($initial->parkedAttemptId())->not->toBeNull();

    // Eloquent has hydrated the model that will be displayed to the CLI operator.
    $changed = false;
    EfacturaUpload::retrieved(function (EfacturaUpload $snapshot) use ($upload, &$changed) {
        if (!$changed && $snapshot->id === $upload->id) {
            $changed = true;
            expect($this->uploads->acceptIndeterminateResend($snapshot, $snapshot->parkedAttemptId()))->toBeTrue();
            ($this->runJob)($upload->fresh());
        }
    });
    $options = $filed ? ['--filed' => $upload->id, '--index' => '6202'] : ['--not-filed' => $upload->id, '--despite-index' => true];
    $question = $filed
        ? "Upload {$upload->id} has ANAF upload index 6201, not 6202. Did you find this invoice in SPV under 6202?"
        : "Upload {$upload->id} has ANAF upload index 6201. Did you check SPV under that index and find the invoice is NOT there? If it is filed, it will be filed twice.";
    $this->artisan('efactura:reconcile', $options)->expectsConfirmation($question, 'yes')
        ->expectsOutputToContain('changed since review')->assertFailed();
    expect($changed)->toBeTrue()
        ->and($upload->fresh()->parkedAttemptId())->not->toBe($initial->parkedAttemptId())
        ->and($upload->fresh()->status)->toBe(UploadStatus::Failed);
    Http::assertSentCount(3);
})->with([false, true]);

it('admits only a transmission claimed before a cross-invoice filing hold', function (bool $claimFirst) {
    $first = ($this->queueInvoice)('HOLD-FIRST-1');
    $other = ($this->queueInvoice)('HOLD-OTHER-2');
    $firstPosts = 0;
    $heldAtPost = null;
    Http::fake(function ($request) use ($first, &$firstPosts, &$heldAtPost) {
        if (str_contains($request->url(), '/stareMesaj')) {
            return anafStatus('nok', '7120');
        }
        $index = '7110';
        if (str_contains($request->body(), 'HOLD-FIRST-1') && ++$firstPosts === 2) {
            $heldAtPost = $first->fresh()->isFilingHeld();
            $index = '7111';
        }

        return Http::response(['ExecutionStatus' => '0', 'index_incarcare' => $index]);
    });
    ($this->runJob)($first);
    expect($first->fresh()->upload_index)->toBe('7110');
    app(DownloadService::class)->checkStatus($first->fresh());
    expect($first->fresh()->failure_reason)->toBe(FailureReason::Validation);
    $this->uploads->queueUpload($first->uploadable);
    $held = false;
    $first->getConnection()->listen(function ($query) use ($claimFirst, $other, &$held) {
        if ($held || !str_starts_with(strtolower($query->sql), 'update') || !str_contains($query->sql, 'preparation_owner')) {
            return;
        }
        $sql = str_replace(['"', '`'], '', $query->sql);
        $matches = $claimFirst ? str_contains($sql, 'transmission_attempt_id = ?') && str_contains($sql, 'xml_path = ?')
            : str_contains($sql, 'set preparation_owner = ?');
        if ($matches) {
            $held = true;
            ($this->runJob)($other);
        }
    });

    ($this->runJob)($first->fresh());
    ($this->runJob)($first->fresh());
    expect([$held, $first->fresh()->isFilingHeld(), $other->fresh()->isFilingHeld(), $firstPosts, $heldAtPost])
        ->toBe([true, true, true, $claimFirst ? 2 : 1, $claimFirst ? true : null]);
    expect($first->getConnection()->table('efactura_filing_references')
        ->where('upload_id', $first->id)->where('kind', 'receipt')->where('upload_index', '7111')->exists())->toBe($claimFirst);
    $this->artisan('efactura:status', ['--upload' => $first->id])
        ->expectsOutputToContain('finance and support review')->assertSuccessful();
    Http::assertSentCount($claimFirst ? 4 : 3);
})->with([false, true]);

it('preserves the operator-linked index and its re-parked archive against a delayed original response', function (bool $refused) {
    $row = ($this->queueInvoice)('VERIFIED-1');
    $archive = null;
    $reviewedPark = null;
    Http::fake(function ($request) use ($row, $refused, &$archive, &$reviewedPark) {
        if (str_contains($request->url(), '/stareMesaj')) {
            return anafStatus(null, '7090', 'Provider could not decide the reviewed index.');
        }
        if (str_contains($request->url(), '/descarcare')) {
            return Http::response(responseZip());
        }
        $this->travel(35)->minutes();
        expect($this->uploads->sweepStaleUploads(30))->toBe(1);
        $park = $row->fresh();
        expect($this->uploads->resolveParkedAsFiled($park, $park->parkedAttemptId(), '7080'))->toBeTrue();
        $reader = app(DownloadService::class);
        $reader->checkStatus($row->fresh());
        $reviewedPark = $row->fresh()->parkedAttemptId();
        $reader->downloadResponse($row->fresh());
        $archive = $row->fresh()->response_path;

        return $refused ? Http::response('definitively refused', 400)
            : Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '7081']);
    });
    ($this->runJob)($row);
    $actual = $row->fresh();
    expect($archive)->not->toBeNull()->and($reviewedPark)->not->toBeNull()
        ->and($actual->response_path)->toBe($archive)->and($actual->download_id)->toBe('7090')
        ->and($actual->upload_index)->toBe('7080')->and($actual->upload_index_origin)->toBe('linked')
        ->and($actual->failure_reason)->toBe(FailureReason::Indeterminate)
        ->and($actual->earlier_upload_index)->toBe($refused ? null : '7081')
        ->and($actual->parkedAttemptId())->toBe($refused ? $reviewedPark : null);
    expect(fn () => $this->uploads->queueUpload($actual->uploadable))
        ->toThrow(DuplicateUploadException::class);
    expect($actual->getConnection()->table('efactura_filing_references')->where(['upload_id' => $row->id,
        'kind' => 'receipt', 'upload_index' => '7081'])->exists())->toBe(!$refused);
    ($this->runJob)($actual);
    Http::assertSentCount(3);
})->with([false, true]);

it('adopts the earlier positive receipt when the authorized successor failed locally before claiming a transmission', function (bool $reassigned) {
    $row = ($this->queueInvoice)('ORIGINAL-1');
    $invoice = $row->uploadable;
    $other = EfacturaToken::create(['cui' => '87654321', 'access_token' => 'other', 'refresh_token' => 'other-refresh',
        'expires_at' => now()->addHour(), 'is_active' => true]);
    $originalXml = null;
    $localFailure = null;
    Http::fake(function ($request) use ($row, $invoice, $other, $reassigned, &$originalXml, &$localFailure) {
        if (str_contains($request->url(), '/stareMesaj')) {
            return anafStatus('ok', '7119');
        }
        $this->uploads->parkStrandedUploadAsIndeterminate($row->fresh(), 'worker lost its response');
        $park = $row->fresh();
        $originalXml = $park->xml_path;
        expect($this->uploads->acceptIndeterminateResend($park, $park->parkedAttemptId()))->toBeTrue();
        $invoice->update(['number' => 'INVALID', 'cui' => $reassigned ? $other->cui : $this->issuer->cui]);
        $this->uploads->queueB2CUpload($invoice);
        if ($reassigned) {
            $this->issuer->update(['is_active' => false]);
        }
        ($this->runJob)($row->fresh());
        $localFailure = $row->fresh()->failure_reason;

        return Http::response(['ExecutionStatus' => '0', 'index_incarcare' => '7118']);
    });
    ($this->runJob)($row);
    $actual = $row->fresh();
    expect($localFailure)->toBe(FailureReason::Validation)
        ->and($actual->status)->toBe(UploadStatus::Processing)->and($actual->upload_index)->toBe('7118')
        ->and($actual->earlier_upload_index)->toBeNull()->and($actual->efactura_token_id)->toBe($this->issuer->id)
        ->and($actual->xml_path)->toBe($originalXml)->and($actual->is_b2c)->toBeFalse();
    ($this->runJob)($actual);
    Http::assertSentCount(1);
    $this->issuer->update(['is_active' => true]);
    app(DownloadService::class)->checkStatus($row->fresh());
    expect($row->fresh()->status)->toBe(UploadStatus::Completed);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/stareMesaj')
        && $request->hasHeader('Authorization', 'Bearer access'));
    Http::assertSentCount(2);
})->with([true, false]);

it('retains the original XML and its identity through an unsent retry and a later replacement POST', function (string $decision) {
    $upload = ($this->queueInvoice)('RETRY-1');
    $invoice = $upload->uploadable;
    Http::fake(['*/upload*' => Http::sequence()
        ->push($decision === 'recycled' ? 'ANAF refused the document' : '', $decision === 'recycled' ? 400 : 200)
        ->push(['index_incarcare' => '7510'])]);
    ($this->runJob)($upload);
    $first = $upload->fresh();
    expect($first->failure_reason)->toBe($decision === 'recycled' ? FailureReason::Validation : FailureReason::Indeterminate)
        ->and($first->xml_disk)->toBe('original')->and($first->xml_path)->not->toBeNull()
        ->and($first->upload_index)->toBeNull()
        ->and($first->transmission_attempt_id)->not->toBeNull()->not->toBe($first->failure_outcome_id);
    $firstXml = Storage::disk($first->xml_disk)->get($first->xml_path);

    config(['efactura.storage.disk' => 'later']);
    $invoice->update(['number' => 'INVALID']);
    match ($decision) {
        'recycled' => $this->uploads->queueUpload($invoice),
        'resend' => expect($this->uploads->acceptIndeterminateResend($first, $first->parkedAttemptId()))->toBeTrue(),
        'absent' => expect($this->uploads->resolveIndeterminateAsNotFiled($first))->toBeTrue(),
    };
    $retry = $upload->fresh();
    expect($retry->status)->toBe(UploadStatus::Pending)->and($retry->transmission_attempt_id)->toBe($first->transmission_attempt_id);
    ($this->runJob)($retry);
    Http::assertSentCount(1);

    $current = $retry->fresh();
    expect($current->failure_reason)->toBe(FailureReason::Validation)
        ->and($current->xml_path)->toBeNull()->and($current->xml_disk)->toBeNull();
    $invoice->update(['number' => 'RETRY-2']);
    ($this->runJob)($this->uploads->queueUpload($invoice));
    $replacement = $current->fresh();
    expect($replacement->status)->toBe(UploadStatus::Processing)->and($replacement->upload_index)->toBe('7510')
        ->and($replacement->transmission_attempt_id)->not->toBe($first->transmission_attempt_id)
        ->and(Storage::disk($replacement->xml_disk)->get($replacement->xml_path))->toContain('RETRY-2');
    Http::assertSentCount(2);

    $history = $replacement->getConnection()->table('efactura_filing_references')
        ->where('upload_id', $replacement->id)->where('kind', $decision)->sole();
    // A definitive refusal identifies the transmission. A human decision identifies the park reviewed.
    expect($history->attempt_id)->toBe($decision === 'recycled' ? $first->transmission_attempt_id : $first->failure_outcome_id)
        ->and($history->issuer_cui)->toBe($this->issuer->cui)->and($history->upload_index)->toBe('')
        ->and($history->xml_disk)->toBe($first->xml_disk)->and($history->xml_path)->toBe($first->xml_path)
        ->and(Storage::disk($history->xml_disk)->get($history->xml_path))->toBe($firstXml);
})->with(['recycled', 'resend', 'absent']);

describe('retaining evidence when a filing moves', function () {
    beforeEach(function () {
        $this->reads = app(DownloadService::class);
        $this->history = fn (EfacturaUpload $row) => DB::table('efactura_filing_references')->where('upload_id', $row->id);
        // Pause the real worker after the receipt transaction and its callbacks. On resumption
        // writeOutcome retries this write, without manufacturing either a receipt or a second POST.
        $this->loseAcknowledgement = function () {
            $worker = Fiber::getCurrent();
            $once = true;
            DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, function () use ($worker, &$once) {
                if ($once && $worker === Fiber::getCurrent()) {
                    $once = false;
                    Fiber::suspend('committed');
                    throw new RuntimeException('receipt commit acknowledgement lost');
                }
            });
        };
        $this->receiptWorker = fn (EfacturaUpload $row) => new Fiber(fn () => ($this->runJob)($row));
    });

    it('replays an ordinary ANAF receipt without changing its verdict, archive or notifications', function (string $stage) {
        Event::fake([InvoiceUploaded::class, FilingAttributionChanged::class]);
        $row = ($this->queueInvoice)('REPLAY-1');
        Http::fake([
            '*/upload*' => function () {
                ($this->loseAcknowledgement)();

                return Http::response(['index_incarcare' => '7210']);
            },
            '*/stareMesaj*' => anafStatus('ok', '7211'),
            '*/descarcare*' => fn () => Http::response(responseZip(['invoice.xml' => Storage::disk('original')->get($row->fresh()->xml_path)])),
        ]);
        $worker = ($this->receiptWorker)($row);
        expect($worker->start())->toBe('committed');

        if ($stage !== 'receipt') {
            $this->reads->checkStatus($row->fresh());
        }
        if ($stage === 'archive') {
            expect($this->reads->downloadResponse($row->fresh()))->toBeTrue();
        }

        $settled = $row->fresh();
        expect($settled->upload_index)->toBe('7210')
            ->and($settled->status)->toBe($stage === 'receipt' ? UploadStatus::Processing : UploadStatus::Completed);
        $worker->resume();
        expect($worker->isTerminated())->toBeTrue()
            ->and($row->fresh()->getAttributes())->toBe($settled->getAttributes())
            ->and(($this->history)($row)->count())->toBe(0);
        Event::assertDispatchedTimes(InvoiceUploaded::class, 1);
        Event::assertNotDispatched(FilingAttributionChanged::class);
        Http::assertSentCount(match ($stage) {
            'receipt' => 1, 'verdict' => 2, 'archive' => 3
        });
    })->with(['receipt', 'verdict', 'archive']);

    it('discovers a newly visible legacy claimant before treating the same worker receipt as a replay', function () {
        Event::fake([InvoiceUploaded::class, FilingAttributionChanged::class]);
        $owner = ($this->queueInvoice)('CURRENT-1');
        Http::fake(['*/upload*' => function () {
            ($this->loseAcknowledgement)();

            return Http::response(['index_incarcare' => '7240']);
        }]);
        $worker = ($this->receiptWorker)($owner);
        expect($worker->start())->toBe('committed');
        // A migrated row can become visible without any v4 transmission identity or recorded receipt.
        $historical = ($this->queueInvoice)('LEGACY-2');
        $historical->update(['status' => UploadStatus::Processing, 'upload_index' => '7240']);
        $worker->resume();

        foreach ([$owner, $historical] as $initial) {
            $held = $initial->fresh();
            expect($held->conflicting_upload_index)->toBe('7240')
                ->and($held->relatedDisputedUploads()->modelKeys())->toBe([$owner->id, $historical->id]);
        }
        expect(($this->history)($historical)->where('kind', 'receipt')->exists())->toBeFalse();
        Event::assertDispatchedTimes(FilingAttributionChanged::class, 2);
        Event::assertDispatchedTimes(InvoiceUploaded::class, 1);
        Http::assertSentCount(1);
    });

    it('rolls back both the displaced receipt and its operator link without notifying subscribers', function () {
        $row = ($this->queueInvoice)('ROLLBACK-1');
        Http::fake([
            '*/upload*' => Http::response(['index_incarcare' => '7250']),
            '*/stareMesaj*' => anafStatus('nok'),
        ]);
        ($this->runJob)($row);
        $this->reads->checkStatus($row->fresh());
        $reviewed = $row->fresh();
        $parkedAttempt = $reviewed->parkedAttemptId();
        $historyBeforeLink = ($this->history)($row)->count();
        Event::fake([InvoiceUploaded::class, FilingAttributionChanged::class]);

        DB::beginTransaction();
        try {
            expect($this->uploads->resolveParkedAsFiled($reviewed, $parkedAttempt, '7251'))->toBeTrue();
            expect(($this->history)($row)->where('upload_index', '7250')->where('kind', 'receipt')
                ->where('attempt_id', $reviewed->transmission_attempt_id)->exists())->toBeTrue();
            Event::assertNotDispatched(InvoiceUploaded::class);
        } finally {
            DB::rollBack();
        }
        $restored = $row->fresh();
        expect($restored->upload_index)->toBe('7250')->and($restored->parkedAttemptId())->toBe($parkedAttempt)
            ->and(($this->history)($row)->count())->toBe($historyBeforeLink);
        Event::assertNotDispatched(InvoiceUploaded::class);
        Event::assertNotDispatched(FilingAttributionChanged::class);
        expect($this->uploads->resolveParkedAsFiled($restored, $restored->parkedAttemptId(), '7251'))->toBeTrue();
        Event::assertDispatchedTimes(InvoiceUploaded::class, 1);
        Http::assertSentCount(2);
    });

    it('keeps the SPV link and genuine receipt distinct through a later relink and worker replay', function (bool $linkFirst) {
        Event::fake([InvoiceUploaded::class, FilingAttributionChanged::class]);
        $row = ($this->queueInvoice)('SPV-ORDER-1');
        $archive = responseZip();
        Http::fake([
            '*/upload*' => function () use ($row, $linkFirst) {
                if ($linkFirst) {
                    $this->travel(35)->minutes();
                    expect($this->uploads->sweepStaleUploads(30))->toBe(1);
                    expect($this->uploads->resolveIndeterminateAsFiled($row->fresh(), '7310'))->toBeTrue();
                }
                ($this->loseAcknowledgement)();

                return Http::response(['index_incarcare' => '7310']);
            },
            '*/stareMesaj*' => anafStatus(null, '7311', 'No verdict for this filing'),
            '*/descarcare*' => Http::response($archive, 200, ['Content-Type' => 'application/zip']),
        ]);
        $worker = ($this->receiptWorker)($row);
        expect($worker->start())->toBe('committed');
        $this->reads->checkStatus($row->fresh());
        expect($this->reads->downloadResponse($row->fresh()))->toBeTrue();
        $reviewed = $row->fresh();
        $reviewedArchive = $reviewed->response_path;
        expect($reviewedArchive)->not->toBeNull();

        if (!$linkFirst) {
            expect($this->uploads->resolveParkedAsFiled($reviewed, $reviewed->parkedAttemptId(), '7310'))->toBeTrue();
            $this->reads->checkStatus($row->fresh());
        }
        $linked = $row->fresh();
        expect($linked->canAcceptIndeterminateResend())->toBeFalse()
            ->and($this->uploads->resolveParkedAsFiled($linked, $linked->parkedAttemptId(), '7312'))->toBeTrue();
        $beforeReplay = $row->fresh();
        $worker->resume();

        $evidence = ($this->history)($row)->where('issuer_cui', $this->issuer->cui)->where('upload_index', '7310');
        $receipt = (clone $evidence)->where('kind', 'receipt')->sole();
        $stored = (clone $evidence)->where('response_path', $reviewedArchive)->first();
        expect($row->fresh()->getAttributes())->toBe($beforeReplay->getAttributes())
            ->and($beforeReplay->upload_index)->toBe('7312')->and($beforeReplay->upload_index_origin)->toBe('linked')
            ->and($receipt->attempt_id)->toBe($reviewed->transmission_attempt_id)
            ->and(Storage::disk($receipt->xml_disk)->get($receipt->xml_path))->toContain('SPV-ORDER-1')
            ->and($stored)->not->toBeNull()->and(Storage::disk($stored->response_disk)->get($stored->response_path))->toBe($archive);
        Event::assertDispatchedTimes(InvoiceUploaded::class, $linkFirst ? 2 : 3);
        Event::assertNotDispatched(FilingAttributionChanged::class);
        Http::assertSentCount($linkFirst ? 3 : 4);
    })->with(['SPV first' => true, 'ANAF first' => false]);

    it('preserves both filings when a displaced receipt is disputed and an earlier worker replays it', function (bool $changeGrant) {
        Event::fake([InvoiceUploaded::class, FilingAttributionChanged::class]);
        $owner = ($this->queueInvoice)('MOVED-1');
        $otherGrant = EfacturaToken::create([
            'cui' => '87654321', 'access_token' => 'other', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour(),
        ]);
        $destination = $changeGrant ? $otherGrant : $this->issuer;
        $newIndex = $changeGrant ? '7410' : '7412';
        $first = true;
        $archive = responseZip();
        Http::fake([
            '*/upload*' => function ($request) use (&$first, $newIndex) {
                if ($first) {
                    $first = false;
                    ($this->loseAcknowledgement)();
                }
                $index = str_contains($request->body(), 'MOVED-REPLACEMENT-1') ? $newIndex : '7410';

                return Http::response(['index_incarcare' => $index]);
            },
            '*/stareMesaj*' => Http::sequence()->pushResponse(anafStatus('nok', '7411', 'Rejected by ANAF'))
                ->pushResponse(anafStatus('ok', '7413')),
            '*/descarcare*' => fn ($request) => Http::response(
                str_contains($request->url(), '7411') ? $archive : responseZip(['invoice.xml' => Storage::disk('later')->get($owner->fresh()->xml_path)]),
                200, ['Content-Type' => 'application/zip'],
            ),
        ]);

        $worker = ($this->receiptWorker)($owner);
        expect($worker->start())->toBe('committed');
        $this->reads->checkStatus($owner->fresh());
        expect($this->reads->downloadResponse($owner->fresh()))->toBeTrue();
        $rejection = $owner->fresh();
        $invoice = $owner->uploadable;
        $invoice->update(['number' => 'MOVED-REPLACEMENT-1', 'cui' => $destination->cui]);
        config(['efactura.storage.disk' => 'later']);
        $replacement = $this->uploads->queueUpload($invoice);
        ($this->runJob)($replacement);
        $this->reads->checkStatus($owner->fresh());
        expect($this->reads->downloadResponse($owner->fresh()))->toBeTrue();
        $current = $owner->fresh();
        expect($current->efactura_token_id)->toBe($destination->id)->and($current->isFilingHeld())->toBeFalse()
            ->and($current->status)->toBe(UploadStatus::Completed)->and($current->upload_index)->toBe($newIndex)
            ->and($current->transmission_attempt_id)->not->toBe($rejection->transmission_attempt_id);

        $replacementXml = Storage::disk($current->xml_disk)->get($current->xml_path);
        $replacementArchive = Storage::disk($current->response_disk)->get($current->response_path);
        expect($current->xml_disk)->toBe('later')->and($replacementXml)->toContain('MOVED-REPLACEMENT-1', $destination->cui);

        $claimants = [($this->queueInvoice)('MOVED-2'), ($this->queueInvoice)('MOVED-3')];
        foreach ($claimants as $claimant) {
            ($this->runJob)($claimant);
        }
        $beforeReplay = Event::dispatched(FilingAttributionChanged::class)->count();
        $worker->resume();
        $held = $owner->fresh();
        expect($held->relatedDisputedUploads()->modelKeys())->toBe([$owner->id, $claimants[0]->id, $claimants[1]->id])
            ->and($held->disputedIssuerCui())->toBe($this->issuer->cui)
            ->and($held->efactura_token_id)->toBe($destination->id)->and($held->earlier_upload_index)->toBeNull()
            ->and($held->xml_disk)->toBe($current->xml_disk)->and($held->xml_path)->toBe($current->xml_path)
            ->and(Storage::disk($held->xml_disk)->get($held->xml_path))->toBe($replacementXml)
            ->and(Storage::disk($held->response_disk)->get($held->response_path))->toBe($replacementArchive);
        $successorEvidence = ($this->history)($owner)->where('response_path', $current->response_path);
        if (!$changeGrant) {
            $snapshot = $successorEvidence->where('upload_index', $newIndex)->sole();
            expect($snapshot->issuer_cui)->toBe($destination->cui)->and($snapshot->attempt_id)->toBe($current->transmission_attempt_id)
                ->and($snapshot->download_id)->toBe('7413')->and(Storage::disk($snapshot->response_disk)->get($snapshot->response_path))->toBe($replacementArchive);
        } else {
            expect($successorEvidence->where('issuer_cui', $this->issuer->cui)->exists())->toBeFalse();
        }
        $original = ($this->history)($owner)->where('issuer_cui', $this->issuer->cui)->where('upload_index', '7410');
        $receipt = (clone $original)->where('kind', 'receipt')->sole();
        $evidence = (clone $original)->where('response_path', $rejection->response_path)->first();
        expect($receipt->attempt_id)->toBe($rejection->transmission_attempt_id)
            ->and($receipt->xml_disk)->toBe('original')->and(Storage::disk($receipt->xml_disk)->get($receipt->xml_path))->toContain($this->issuer->cui)
            ->and($evidence)->not->toBeNull()->and(Storage::disk($evidence->response_disk)->get($evidence->response_path))->toBe($archive)
            ->and($beforeReplay)->toBeGreaterThan(0);
        Event::assertDispatchedTimes(FilingAttributionChanged::class, $beforeReplay);
        Event::assertDispatchedTimes(InvoiceUploaded::class, 2);
        Http::assertSentCount(8);
    })->with(['same number under a different grant' => true, 'different number under the same grant' => false]);
});
