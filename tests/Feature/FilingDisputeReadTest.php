<?php

declare(strict_types=1);

use BeeCoded\EFactura\Enums\StatusCheckOutcome;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Events\InvoiceFailed;
use BeeCoded\EFactura\Events\InvoiceProcessed;
use BeeCoded\EFactura\Jobs\CheckUploadStatuses;
use BeeCoded\EFactura\Jobs\DownloadResponses;
use BeeCoded\EFactura\Jobs\ProcessSingleUpload;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Services\DownloadService;
use BeeCoded\EFactura\Services\UploadService;
use BeeCoded\EFactura\Tests\Fixtures\TestInvoice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['efactura-sdk.rate_limits.enabled' => false, 'efactura-sdk.http.retry_times' => 1, 'efactura.storage.disk' => 'private-filings']);
    $this->disk = Storage::fake('private-filings');
    $this->issuer = EfacturaToken::create([
        'cui' => '12345678', 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour(),
    ]);
    $uploads = app(UploadService::class);
    $queue = fn (string $number) => $uploads->queueUpload(TestInvoice::create([
        'number' => $number, 'cui' => $this->issuer->cui, 'total' => 100,
    ]));
    $this->incumbent = $queue('HELD-1');
    $this->claimant = $queue('HELD-2');
    $this->runJob = fn ($row) => app()->call([new ProcessSingleUpload($row), 'handle']);
    Http::fake(['*/upload?*' => fn (Request $request) => Http::response([
        'ExecutionStatus' => '0',
        'index_incarcare' => match (true) {
            str_contains($request->body(), 'HELD-3') => '4712',
            str_contains($request->body(), 'REJECTED-4') => '4713',
            default => '4711',
        },
    ])]);
    ($this->runJob)($this->incumbent);
    $this->incumbent->refresh();
    expect($this->incumbent->status)->toBe(UploadStatus::Processing);
    $this->reads = app(DownloadService::class);
    Event::fake([InvoiceFailed::class, InvoiceProcessed::class]);
});

it('fences a status answer for an incumbent when a competing ANAF receipt arrives mid-read', function (Closure $answer) {
    Http::fake(['*stareMesaj*' => function () use ($answer) {
        ($this->runJob)($this->claimant);

        return $answer();
    }]);

    $this->reads->checkStatus($this->incumbent);
    $held = $this->incumbent->fresh();
    expect($held->conflicting_upload_index)->toBe('4711')
        ->and($held->status)->toBe(UploadStatus::Processing)
        ->and($held->download_id)->toBeNull()
        ->and($held->status_failures)->toBe(0);
    Event::assertNotDispatched(InvoiceFailed::class, fn ($event) => $event->upload->id === $held->id);
    Event::assertNotDispatched(InvoiceProcessed::class);

    $this->reads->checkAllStatuses($this->issuer);
    expect($this->reads->checkStatus($this->incumbent))->toBe(StatusCheckOutcome::NotPollable);
    Queue::fake();
    app()->call([new CheckUploadStatuses, 'handle']);
    Queue::assertNothingPushed();
    // Installing the status fake starts a new recording: one status read and the intervening POST.
    Http::assertSentCount(2);
})->with([
    'accepted' => [fn () => anafStatus('ok', '8001')],
    'rejected' => [fn () => anafStatus('nok', '8001', 'Refused')],
    'no verdict' => [fn () => anafStatus(null, null, 'Unknown index')],
    'permanent read failure' => [fn () => Http::response('Forbidden', 403)],
]);

it('keeps an earlier verdict and fences a response arriving after a conflicting provider receipt', function (bool $validZip) {
    Http::fake(['*stareMesaj*' => anafStatus('ok', '8080')]);
    $this->reads->checkStatus($this->incumbent);
    $accepted = $this->incumbent->fresh();
    expect($accepted->status)->toBe(UploadStatus::Completed);
    $xml = $this->disk->get($accepted->xml_path);
    Http::fake(['*descarcare*' => function () use ($validZip, $xml) {
        ($this->runJob)($this->claimant);

        return Http::response($validZip ? responseZip(['invoice.xml' => $xml]) : 'broken ZIP', 200, ['Content-Type' => 'application/zip']);
    }]);

    expect($this->reads->downloadResponse($accepted))->toBeFalse();
    $held = $accepted->fresh();
    expect($held->conflicting_upload_index)->toBe('4711')
        ->and($held->status)->toBe(UploadStatus::Completed)
        ->and($held->download_id)->toBe('8080')
        ->and($held->response_path)->toBeNull()
        ->and($held->response_failed_at)->toBeNull()
        ->and($this->disk->allFiles('efactura-test/responses'))->toBe([])
        ->and($this->disk->get($held->xml_path))->toBe($xml);
    Event::assertNotDispatched(InvoiceProcessed::class);
    $this->reads->downloadAllResponses($this->issuer);
    expect($this->reads->downloadResponse($accepted))->toBeFalse();
    Queue::fake();
    app()->call([new DownloadResponses, 'handle']);
    Queue::assertNothingPushed();
    // Since installing the download fake: one ZIP request and the intervening POST.
    Http::assertSentCount(2);
})->with(['real ANAF ZIP' => [true], 'unreadable ANAF ZIP' => [false]]);

it('retains the original response bytes when a conflicting receipt arrives after the response committed', function () {
    Http::fake(['*stareMesaj*' => anafStatus('ok', '8080')]);
    $this->reads->checkStatus($this->incumbent);
    $accepted = $this->incumbent->fresh();
    $archive = responseZip(['invoice.xml' => $this->disk->get($accepted->xml_path)]);
    Http::fake(['*descarcare*' => Http::response($archive, 200, ['Content-Type' => 'application/zip'])]);
    expect($this->reads->downloadResponse($accepted))->toBeTrue();
    $stored = $accepted->fresh();
    ($this->runJob)($this->claimant);

    $held = $stored->fresh();
    expect($held->conflicting_upload_index)->toBe('4711')
        ->and($held->response_disk)->toBe($stored->response_disk)
        ->and($held->response_path)->toBe($stored->response_path)
        ->and(Storage::disk($held->response_disk)->get($held->response_path))->toBe($archive);
    Event::assertDispatchedTimes(InvoiceProcessed::class, 1);
});

it('continues reading unrelated due filings under the same company while competing claims stay held', function () {
    ($this->runJob)($this->claimant);
    $other = app(UploadService::class)->queueUpload(TestInvoice::create([
        'number' => 'HELD-3', 'cui' => $this->issuer->cui, 'total' => 100,
    ]));
    ($this->runJob)($other);
    $other->refresh();
    expect($other->upload_index)->toBe('4712');
    $archive = responseZip(['invoice.xml' => $this->disk->get($other->xml_path)]);
    Http::fake([
        '*stareMesaj*' => anafStatus('ok', '8081'),
        '*descarcare*' => Http::response($archive, 200, ['Content-Type' => 'application/zip']),
    ]);

    app()->call([new CheckUploadStatuses($this->issuer->cui), 'handle']);
    app()->call([new DownloadResponses($this->issuer->cui), 'handle']);
    $other->refresh();
    expect($other->status)->toBe(UploadStatus::Completed)
        ->and($this->disk->get($other->response_path))->toBe($archive)
        ->and($this->incumbent->fresh()->download_id)->toBeNull();
    Http::assertSentCount(2);
    Event::assertDispatchedTimes(InvoiceProcessed::class, 1);
});

it('removes a completed invoice from the awaiting-response scope when a later receipt puts it on hold', function () {
    $other = app(UploadService::class)->queueUpload(TestInvoice::create([
        'number' => 'HELD-3', 'cui' => $this->issuer->cui, 'total' => 100,
    ]));
    ($this->runJob)($other);
    $rejected = app(UploadService::class)->queueUpload(TestInvoice::create([
        'number' => 'REJECTED-4', 'cui' => $this->issuer->cui, 'total' => 100,
    ]));
    ($this->runJob)($rejected);
    Http::fake(['*stareMesaj*' => Http::sequence()->pushResponse(anafStatus('ok', '8081'))
        ->pushResponse(anafStatus('ok', '8082'))->pushResponse(anafStatus('nok', '8083'))]);
    $this->reads->checkStatus($this->incumbent->fresh());
    $this->reads->checkStatus($other->fresh());
    $this->reads->checkStatus($rejected->fresh());
    expect($rejected->fresh()->status)->toBe(UploadStatus::Failed)->and($rejected->fresh()->download_id)->toBe('8083');
    $awaiting = fn () => TestInvoice::efacturaAwaitingResponse()->orderBy('id')->pluck('id')->all();
    expect($awaiting())->toBe([$this->incumbent->uploadable_id, $other->uploadable_id]);

    ($this->runJob)($this->claimant);
    expect($this->incumbent->fresh()->isFilingHeld())->toBeTrue()
        ->and($this->incumbent->fresh()->status)->toBe(UploadStatus::Completed)
        ->and($awaiting())->toBe([$other->uploadable_id]);
});

it('orders an in-progress ANAF answer against the park for a fifth consecutive refused status read', function (bool $progressFirst) {
    $upload = $this->incumbent;
    $progress = new Fiber(fn () => $this->reads->checkStatus($upload->fresh()));
    Http::fake(['*stareMesaj*' => function () use ($progress) {
        if (Fiber::getCurrent() === $progress) {
            Fiber::suspend('waiting for ANAF');

            return anafStatus('in prelucrare');
        }

        return Http::response(['eroare' => 'Status request refused'], 400);
    }]);
    for ($read = 1; $read < DownloadService::MAX_STATUS_FAILURES; $read++) {
        $this->reads->checkStatus($upload->fresh());
    }
    expect($upload->fresh()->status_failures)->toBe(DownloadService::MAX_STATUS_FAILURES - 1);
    expect($progress->start())->toBe('waiting for ANAF');

    if ($progressFirst) {
        // Release the already-issued forced read after the fifth count was observed, immediately before its park would be written.
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($progress) {
            if ($progress->isSuspended() && str_starts_with(strtolower($sql), 'update')
                && in_array('indeterminate', $bindings, true) && in_array('failed', $bindings, true)) {
                $progress->resume();
            }
        });
    }
    expect($this->reads->checkStatus($upload->fresh()))->toBe(StatusCheckOutcome::Failed);
    if (!$progressFirst) {
        $progress->resume();
    }

    expect($progress->isTerminated())->toBeTrue();
    $settled = $upload->fresh();
    if ($progressFirst) {
        expect($settled->status)->toBe(UploadStatus::Processing)->and($settled->status_failures)->toBe(0)
            ->and($settled->failure_reason)->toBeNull()->and($settled->processed_at)->toBeNull();
        Event::assertNotDispatched(InvoiceFailed::class);
        $this->reads->checkStatus($settled);
        expect($settled->fresh()->status_failures)->toBe(1);
    } else {
        expect($settled->status)->toBe(UploadStatus::Failed)->and($settled->status_failures)->toBe(DownloadService::MAX_STATUS_FAILURES)
            ->and($settled->parkedAttemptId())->not->toBeNull();
        Event::assertDispatchedTimes(InvoiceFailed::class, 1);
    }
    Http::assertSentCount(DownloadService::MAX_STATUS_FAILURES + ($progressFirst ? 2 : 1));
})->with(['ANAF progress resets the count first' => true, 'the fifth refusal parks first' => false]);

it('announces only the current parked outcome when the same index is relinked before its earlier failure notification', function () {
    $upload = $this->incumbent;
    $answers = Http::sequence();
    for ($read = 0; $read < DownloadService::MAX_STATUS_FAILURES; $read++) {
        $answers->push(['eroare' => 'Status request refused'], 400);
    }
    $answers->pushResponse(anafStatus(null, null, 'SPV link still has no provider verdict'));
    Http::fake(['*stareMesaj*' => $answers]);

    for ($read = 1; $read < DownloadService::MAX_STATUS_FAILURES; $read++) {
        $this->reads->checkStatus($upload->fresh());
    }
    $earlierOutcome = null;
    DB::transaction(function () use ($upload, &$earlierOutcome) {
        // After the fifth refusal commits, an operator confirms this same index and its
        // new status read parks again before the earlier after-commit notice is delivered.
        DB::afterCommit(function () use ($upload, &$earlierOutcome) {
            $park = $upload->fresh();
            $earlierOutcome = $park->parkedAttemptId();
            expect($earlierOutcome)->not->toBeNull();
            expect(app(UploadService::class)->resolveParkedAsFiled($park, $earlierOutcome, $park->upload_index))->toBeTrue();
            $this->reads->checkStatus($upload->fresh());
        });
        $this->reads->checkStatus($upload->fresh());
        Event::assertNotDispatched(InvoiceFailed::class);
    });

    $current = $upload->fresh();
    expect($current->parkedAttemptId())->not->toBeNull()->not->toBe($earlierOutcome)
        ->and($current->errors)->toContain('SPV link still has no provider verdict');
    Event::assertDispatchedTimes(InvoiceFailed::class, 1);
    Event::assertDispatched(InvoiceFailed::class, fn (InvoiceFailed $event) => $event->upload->failure_outcome_id === $current->failure_outcome_id
        && $event->errors === $current->errors);
    Http::assertSentCount(DownloadService::MAX_STATUS_FAILURES + 1);
});
