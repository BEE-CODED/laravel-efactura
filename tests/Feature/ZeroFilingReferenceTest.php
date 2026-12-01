<?php

declare(strict_types=1);

use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Jobs\CheckUploadStatuses;
use BeeCoded\EFactura\Jobs\DownloadReceivedInvoices;
use BeeCoded\EFactura\Jobs\DownloadResponses;
use BeeCoded\EFactura\Jobs\ProcessSingleUpload;
use BeeCoded\EFactura\Models\EfacturaMessage;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Services\DownloadService;
use BeeCoded\EFactura\Services\MessageSyncService;
use BeeCoded\EFactura\Services\UploadService;
use BeeCoded\EFactura\Tests\Fixtures\TestInvoice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['efactura-sdk.rate_limits.enabled' => false, 'efactura-sdk.http.retry_times' => 1, 'efactura.storage.disk' => 'private-filings']);
    $this->disk = Storage::fake('private-filings');
    $this->issuer = EfacturaToken::create([
        'cui' => '12345678', 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour(), 'is_active' => true,
    ]);
});

it('reads ANAF upload reference and archive ID zero through the public filing operation', function (string $operation) {
    $row = app(UploadService::class)->queueUpload(TestInvoice::create(['number' => 'ZERO-1', 'cui' => $this->issuer->cui, 'total' => 100]));
    $archive = null;
    Http::fake([
        '*/upload?*' => $operation === 'reconcile' ? Http::response('') : Http::response(['index_incarcare' => '0']),
        '*/stareMesaj?id_incarcare=0' => anafStatus('ok', '0'),
        '*/descarcare?id=0' => function () use ($row, &$archive) {
            $archive = responseZip(['invoice.xml' => $this->disk->get($row->fresh()->xml_path)]);

            return Http::response($archive, 200, ['Content-Type' => 'application/zip']);
        },
    ]);
    app()->call([new ProcessSingleUpload($row), 'handle']);

    if ($operation === 'reconcile') {
        expect($row->fresh()->parkedAttemptId())->not->toBeNull();
        $this->artisan('efactura:reconcile', ['--filed' => $row->id, '--index' => '0'])->assertSuccessful();
    }
    expect($row->fresh()->upload_index)->toBe('0');
    if ($operation === 'scheduled' || $operation === 'forced ZIP') {
        app()->call([new CheckUploadStatuses($this->issuer->cui), 'handle']);
        if ($operation === 'scheduled') {
            app()->call([new DownloadResponses($this->issuer->cui), 'handle']);
        } else {
            expect(app(DownloadService::class)->downloadResponse($row->fresh()))->toBeTrue();
        }
    } else {
        $this->artisan('efactura:status', ['--upload' => $row->id])->assertSuccessful();
    }

    $completed = $row->fresh();
    expect($completed->status)->toBe(UploadStatus::Completed)->and($completed->download_id)->toBe('0')
        ->and($completed->response_path)->not->toBeNull()->and($archive)->not->toBeNull()
        ->and(Storage::disk($completed->response_disk)->get($completed->response_path))->toBe($archive);
    Http::assertSentCount(3);
})->with(['scheduled', 'forced ZIP', 'status command', 'reconcile']);

it('downloads a received invoice whose ANAF listing supplies numeric ID zero', function (bool $scheduled) {
    $archive = responseZip();
    Http::fake([
        '*/listaMesajePaginatieFactura*' => Http::response([
            'cui' => $this->issuer->cui, 'serial' => '1234AA456', 'titlu' => 'Lista Mesaje',
            'mesaje' => [[
                'data_creare' => now('Europe/Bucharest')->subHour()->format('YmdHi'), 'cif' => $this->issuer->cui,
                'id_solicitare' => '71', 'detalii' => 'Factura primita', 'tip' => 'FACTURA PRIMITA', 'id' => 0,
            ]],
        ]),
        '*/descarcare?id=0' => Http::response($archive, 200, ['Content-Type' => 'application/zip']),
    ]);
    expect(app(MessageSyncService::class)->syncMessages($this->issuer))->toBe(1);
    $message = EfacturaMessage::query()->sole();
    expect($message->download_id)->toBe('0');
    if ($scheduled) {
        app()->call([new DownloadReceivedInvoices($this->issuer->cui), 'handle']);
    } else {
        expect(app(DownloadService::class)->downloadMessage($message))->toBeTrue();
    }
    $message->refresh();
    expect($message->is_downloaded)->toBeTrue()->and($this->disk->get($message->xml_path))->toBe($archive);
    Http::assertSentCount(2);
})->with(['scheduled' => true, 'forced' => false]);
