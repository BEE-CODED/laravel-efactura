<?php

declare(strict_types=1);

use BeeCoded\EFactura\Enums\ResponseVerification;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Events\InvoiceProcessed;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Models\EfacturaUpload;
use BeeCoded\EFactura\Services\DownloadService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->freezeSecond();
    $token = EfacturaToken::create(['cui' => '12345678', 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour()]);
    $this->upload = EfacturaUpload::create([
        'efactura_token_id' => $token->id,
        'uploadable_type' => 'App\\Models\\Invoice',
        'uploadable_id' => 1,
        'status' => UploadStatus::Completed,
        'upload_index' => '7001',
        'download_id' => '9001',
        'processed_at' => now(),
    ]);
    config(['efactura.storage.disk' => 'private-archives']);
    $this->archives = Storage::fake('private-archives');
    Http::preventStrayRequests();
});

it('keeps the winning bytes when competing workers store different ANAF replies within one second', function () {
    $other = Storage::fake('other-worker');
    $winner = responseZip(['invoice.xml' => '<Winner/>']);
    $loser = responseZip(['invoice.xml' => '<Loser/>']);
    $writes = [];
    $archiveDisk = Mockery::mock($this->archives)->makePartial();
    $archiveDisk->shouldReceive('put')->twice()->andReturnUsing(function ($key, $bytes, $options = []) use (&$writes) {
        $writes[] = $key;
        if (count($writes) === 2) {
            config(['efactura.storage.disk' => 'other-worker']);
        }

        return $this->archives->put($key, $bytes, $options);
    });
    Storage::set('private-archives', $archiveDisk);
    Event::fake([InvoiceProcessed::class]);
    $nested = false;
    Http::fake(['*descarcare*' => function () use (&$nested, $winner, $loser) {
        if ($nested) {
            return Http::response($winner, 200, ['Content-Type' => 'application/zip']);
        }
        $nested = true;
        app(DownloadService::class)->downloadResponse($this->upload->fresh());

        return Http::response($loser, 200, ['Content-Type' => 'application/zip']);
    }]);

    expect(app(DownloadService::class)->downloadResponse($this->upload))->toBeFalse();
    $upload = $this->upload->fresh();
    expect($this->archives->get($upload->response_path))->toBe($winner)
        ->and(array_unique($writes))->toHaveCount(2)
        ->and($upload->response_disk)->toBe('private-archives')
        ->and($upload->response_path)->toBe($writes[0])
        ->and($this->archives->allFiles())->toBe([$writes[0]])
        ->and($other->allFiles())->toBe([]);
    Event::assertDispatchedTimes(InvoiceProcessed::class, 1);
});

it('verifies against the producer disk on an independent worker and records its private response location', function (bool $legacy) {
    $uploadedXml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cbc:ID>INV-1</cbc:ID></Invoice>';
    $path = 'uploads/original.xml';
    $sourceDisk = $legacy ? 'private-archives' : 'private-uploads';
    $source = $legacy ? $this->archives : Storage::fake($sourceDisk);
    $source->put($path, $uploadedXml);
    $this->upload->forceFill(['xml_path' => $path, 'xml_disk' => $legacy ? null : $sourceDisk])->save();
    // A worker has its own local filesystem and independently mounts the shared root.
    $local = Storage::fake('worker-local');
    config([
        'filesystems.default' => 'worker-local',
        "filesystems.disks.{$sourceDisk}" => ['driver' => 'local', 'root' => $source->path('')],
    ]);
    Storage::forgetDisk($sourceDisk);
    expect($local->exists($path))->toBeFalse();
    $bytes = responseZip(['invoice.xml' => $uploadedXml]);
    Http::fake(['*descarcare*' => Http::response($bytes, 200, ['Content-Type' => 'application/zip'])]);

    expect(app(DownloadService::class)->downloadResponse($this->upload->fresh()))->toBeTrue();
    $upload = $this->upload->fresh();
    expect($upload->response_verification)->toBe(ResponseVerification::Verified)
        ->and($upload->response_disk)->toBe('private-archives')
        ->and($this->archives->get($upload->response_path))->toBe($bytes)
        ->and($this->archives->getVisibility($upload->response_path))->toBe('private')
        ->and($upload->xml_disk)->toBe($legacy ? null : $sourceDisk);
})->with(['recorded XML disk' => [false], 'historical path only' => [true]]);

it('preserves a committed response when its acknowledgement is lost and the upload no longer names it', function () {
    $bytes = responseZip();
    Http::fake(['*descarcare*' => Http::response($bytes, 200, ['Content-Type' => 'application/zip'])]);
    $auditPath = null;
    Event::listen(TransactionCommitted::class, function () use (&$auditPath) {
        $upload = $this->upload->fresh();
        if ($auditPath !== null || $upload->response_path === null) {
            return;
        }

        // A later resolution keeps the original response as evidence, then clears the live reference.
        $auditPath = $upload->response_path;
        $upload->update(['response_path' => null, 'download_id' => null]);
        throw new RuntimeException('Lost the response-recording acknowledgement');
    });

    try {
        expect(app(DownloadService::class)->downloadResponse($this->upload))->toBeFalse();
    } finally {
        Event::forget(TransactionCommitted::class);
    }

    expect($auditPath)->not->toBeNull()
        ->and($this->upload->fresh()->response_path)->toBeNull()
        ->and($this->archives->get($auditPath))->toBe($bytes);
});
