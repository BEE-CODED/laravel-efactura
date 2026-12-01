<?php

/*
 * This file is part of the Laravel e-Factura package.
 *
 * (c) BEE-CODED <dev.ttl@beecoded.ro>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use BeeCoded\EFactura\Enums\FailureReason;
use BeeCoded\EFactura\Enums\ResponseVerification;
use BeeCoded\EFactura\Enums\UploadStatus;
use BeeCoded\EFactura\Exceptions\DuplicateUploadException;
use BeeCoded\EFactura\Models\EfacturaToken;
use BeeCoded\EFactura\Models\EfacturaUpload;
use BeeCoded\EFactura\Services\UploadService;
use BeeCoded\EFactura\Tests\Fixtures\TestInvoice;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * queueUpload() used to create() unconditionally. Two calls for the same model — a
 * double-clicked button, an application-level retry — produced two Pending rows.
 * Each row passed the per-row atomic claim independently, so BOTH were uploaded and
 * the invoice was filed twice. The trait models the relationship as morphOne (1:1),
 * so the second row was not even reachable through it.
 */
beforeEach(function () {
    $this->token = EfacturaToken::create([
        'cui' => '12345678',
        'access_token' => 'test',
        'refresh_token' => 'test',
        'expires_at' => now()->addHour(),
        'is_active' => true,
    ]);

    $this->invoice = TestInvoice::create([
        'number' => 'INV-001',
        'cui' => '12345678',
        'total' => 100,
    ]);

    $this->uploadService = app(UploadService::class);
});

/**
 * The winning upload commits on another connection after the caller reads its snapshot.
 * PostgreSQL's failed INSERT needs a savepoint. MariaDB's repeatable-read transaction
 * needs a current read to find the winner. SQLite :memory: has no shared second connection.
 */
function raceWinnerTest(object $test, Closure $assertions, ?string $pendingIssuer = null): void
{
    $driver = DB::connection()->getDriverName();
    if ($driver === 'sqlite') {
        test()->markTestSkipped('Requires separate connections to the same database. Runs on PostgreSQL and MariaDB.');
    }

    $default = config('database.default');
    $configuration = config("database.connections.{$default}");
    config(['database.connections.efactura_race_caller' => $configuration, 'database.connections.efactura_race_winner' => $configuration]);
    $winnerConnection = DB::connection('efactura_race_winner');
    $winnerConnection->statement($driver === 'pgsql' ? "SET lock_timeout = '10s'" : 'SET SESSION innodb_lock_wait_timeout = 10');
    $winnerTokenId = $winnerConnection->table('efactura_tokens')->insertGetId([
        'cui' => '99999999', 'access_token' => 'winner', 'refresh_token' => 'winner',
        'expires_at' => now()->addHour(), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    // RefreshDatabase's uncommitted fixtures are invisible on the other connections.
    $test->invoice = TestInvoice::on('efactura_race_winner')->create(['number' => 'INV-RACE-1', 'cui' => '99999999', 'total' => 100])
        ->setConnection('efactura_race_caller');
    $raced = false;
    $extraTokenId = null;
    EfacturaUpload::creating(function () use (&$raced, &$extraTokenId, $test, $winnerConnection, $winnerTokenId, $pendingIssuer) {
        if ($raced) {
            return;
        }
        $raced = true;

        if ($pendingIssuer !== null) {
            $caller = DB::getDefaultConnection();
            DB::setDefaultConnection($winnerConnection->getName());
            try {
                $invoice = clone $test->invoice;
                if ($invoice->cui !== $pendingIssuer) {
                    $extraTokenId = EfacturaToken::create([
                        'cui' => $pendingIssuer, 'access_token' => 'winner', 'refresh_token' => 'winner',
                        'expires_at' => now()->addHour(), 'is_active' => true,
                    ])->id;
                    $invoice->cui = $pendingIssuer;
                }
                $test->uploadService->queueUpload($invoice);
            } finally {
                DB::setDefaultConnection($caller);
            }

            return;
        }

        // This is a separate, committed request. Its terminal state must survive the race.
        $winnerConnection->table('efactura_uploads')->insert([
            'efactura_token_id' => $winnerTokenId,
            'uploadable_type' => TestInvoice::class,
            'uploadable_id' => $test->invoice->id,
            'status' => UploadStatus::Completed->value,
            'standard' => 'UBL',
            'is_extern' => false,
            'is_self_billed' => false,
            'is_b2c' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        DB::setDefaultConnection('efactura_race_caller');
        $assertions();
        expect($raced)->toBeTrue();
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('efactura_race_caller');
        EfacturaUpload::flushEventListeners();
        // Both rows were committed on the winner connection, so RefreshDatabase's
        // rollback does not reach them. Remove them so tests stay isolated.
        $winnerConnection->table('efactura_uploads')
            ->where('uploadable_type', TestInvoice::class)
            ->where('uploadable_id', $test->invoice->id)
            ->delete();
        $winnerConnection->table('efactura_tokens')->whereIn('id', array_filter([$winnerTokenId, $extraTokenId]))->delete();
        $winnerConnection->table($test->invoice->getTable())->where('id', $test->invoice->id)->delete();
        DB::purge('efactura_race_winner');
    }
}

describe('queueUpload duplicate guard', function () {
    it('returns the same record instead of filing the invoice twice', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id);
        expect(EfacturaUpload::count())->toBe(1);
    });

    it('refuses to queue a second upload while one is in flight', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Uploading]);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id);
        expect(EfacturaUpload::count())->toBe(1);
    });

    it('refuses to re-file an invoice ANAF already accepted', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Completed]);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id);
        expect($second->status)->toBe(UploadStatus::Completed);
        expect(EfacturaUpload::count())->toBe(1);
    });

    it('guards B2C uploads too', function () {
        $first = $this->uploadService->queueB2CUpload($this->invoice);
        $second = $this->uploadService->queueB2CUpload($this->invoice);

        expect($second->id)->toBe($first->id);
        expect(EfacturaUpload::count())->toBe(1);
    });

    it('does not confuse two different models', function () {
        $other = TestInvoice::create(['number' => 'INV-002', 'cui' => '12345678', 'total' => 50]);

        $this->uploadService->queueUpload($this->invoice);
        $this->uploadService->queueUpload($other);

        expect(EfacturaUpload::count())->toBe(2);
    });
});

describe('the create/constraint race', function () {
    /**
     * The unique index closes the duplicate-ROW window, but queueFor() was still a
     * SELECT-then-create() with nothing catching the constraint violation. The LOSER of
     * the race got an unhandled QueryException — a 500 — even though the documented
     * contract is idempotent ("returns the existing record") and the docblock advertises
     * only DuplicateUploadException, so callers written to the contract do not catch it.
     * Inside a caller's transaction it also aborted that transaction.
     */
    it('returns the existing row when a concurrent request wins the insert', function () {
        raceWinnerTest($this, function () {
            $upload = $this->uploadService->queueUpload($this->invoice);

            expect($upload->exists)->toBeTrue()
                ->and($upload->uploadable_id)->toBe($this->invoice->id)
                ->and($upload->status)->toBe(UploadStatus::Completed);

            expect(EfacturaUpload::count())->toBe(1);
        });
    });

    /**
     * The service guard is a read-then-create check and cannot win a genuine race:
     * two concurrent requests can both find nothing and both insert. Only the
     * constraint closes that window.
     */
    it('rejects a second upload row for the same model outright', function () {
        $this->uploadService->queueUpload($this->invoice);

        // withSavepointIfNeeded contains the unique violation in a savepoint: on Postgres
        // a bare failed statement poisons the whole (RefreshDatabase) transaction, so the
        // count() below would then throw "current transaction is aborted". The constraint
        // still fires regardless — that is what toThrow() asserts.
        expect(fn () => EfacturaUpload::query()->withSavepointIfNeeded(fn () => EfacturaUpload::create([
            'efactura_token_id' => $this->token->id,
            'uploadable_type' => TestInvoice::class,
            'uploadable_id' => $this->invoice->id,
            'status' => UploadStatus::Pending,
            'standard' => 'UBL',
        ])))->toThrow(QueryException::class);

        expect(EfacturaUpload::count())->toBe(1);
    });
});

describe('queueing with different options', function () {
    /**
     * reuseExistingUpload() returned before $attributes were applied, so queueB2CUpload()
     * on a model with a Pending B2B row handed back the B2B row unchanged, with no signal
     * — and the invoice was then filed to ANAF in the WRONG MODE. Same for standard
     * (UBL vs CII), extern and self_billed.
     *
     * A Pending row has not been transmitted, so the new options are simply applied.
     */
    it('applies the new mode to an upload that has not been sent yet', function () {
        $first = $this->uploadService->queueUpload($this->invoice);

        expect($first->is_b2c)->toBeFalse();

        $second = $this->uploadService->queueB2CUpload($this->invoice);

        expect($second->id)->toBe($first->id)
            ->and($second->is_b2c)->toBeTrue();

        expect($first->fresh()->is_b2c)->toBeTrue();
        expect(EfacturaUpload::count())->toBe(1);
    });

    it('applies a changed standard to a pending upload', function () {
        $first = $this->uploadService->queueUpload($this->invoice);

        $second = $this->uploadService->queueUpload($this->invoice, ['standard' => 'CII', 'extern' => true]);

        expect($second->id)->toBe($first->id)
            ->and($second->standard)->toBe('CII')
            ->and($second->is_extern)->toBeTrue();
    });

    /**
     * Once the document is in flight or filed, its mode is a fact about what was SENT.
     * Silently rewriting it would make the row lie about the filing; silently ignoring
     * the request would file in the wrong mode. Refuse loudly instead.
     */
    it('refuses to change the mode of an upload already in flight', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Uploading]);

        expect(fn () => $this->uploadService->queueB2CUpload($this->invoice))
            ->toThrow(DuplicateUploadException::class);

        expect($first->fresh()->is_b2c)->toBeFalse();
    });

    it('refuses to change the mode of an upload ANAF already accepted', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Completed]);

        expect(fn () => $this->uploadService->queueUpload($this->invoice, ['standard' => 'CII']))
            ->toThrow(DuplicateUploadException::class);

        expect($first->fresh()->standard)->toBe('UBL');
    });

    /**
     * Re-queueing with the SAME options stays idempotent — that is the double-click case.
     */
    it('stays idempotent when the options are unchanged', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Uploading]);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id)
            ->and($second->status)->toBe(UploadStatus::Uploading);
    });

    // Resetting them would discard ANAF's wait and the transient cap on every idempotent call.
    it('keeps a pending upload\'s next try and attempt count when it is queued again', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $next = now()->addMinutes(10)->startOfSecond();
        EfacturaUpload::whereKey($first->id)->update(['next_poll_at' => $next, 'status_failures' => 2]);

        $this->uploadService->queueUpload($this->invoice);

        expect($first->fresh())->status_failures->toBe(2)
            ->and($first->fresh()->next_poll_at->equalTo($next))->toBeTrue();
    });

    // The company's current token is part of what a re-queue asks for.
    it('moves a pending upload to the company\'s current token, and refuses a filed one for another company', function () {
        $other = EfacturaToken::create([
            'cui' => '87654321',
            'access_token' => 'test',
            'refresh_token' => 'test',
            'expires_at' => now()->addHour(),
            'is_active' => true,
        ]);
        $first = $this->uploadService->queueUpload($this->invoice);
        $this->invoice->update(['cui' => '87654321']);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id)
            ->and($second->efactura_token_id)->toBe($other->id);

        EfacturaUpload::whereKey($first->id)->update(['status' => UploadStatus::Completed, 'efactura_token_id' => $this->token->id]);

        expect(fn () => $this->uploadService->queueUpload($this->invoice))
            ->toThrow(DuplicateUploadException::class, 'efactura_token_id');
    });

    // Its job refused the old data while it was queued again: the row is decided again and recycled.
    it('recycles a pending upload that failed while it was queued again', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $failed = false;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$failed, $first) {
            if (!$failed && str_starts_with(strtolower($query), 'update') && str_contains($query, 'is_b2c') && in_array('pending', $bindings, true)) {
                $failed = true;
                EfacturaUpload::whereKey($first->id)->update(['status' => UploadStatus::Failed, 'failure_reason' => FailureReason::Validation]);
            }
        });

        $second = $this->uploadService->queueUpload($this->invoice, ['extern' => true]);

        expect($failed)->toBeTrue()
            ->and($second->id)->toBe($first->id)
            ->and($second->status)->toBe(UploadStatus::Pending)
            ->and($second->is_extern)->toBeTrue()
            ->and($second->failure_reason)->toBeNull();
    });

    it('refuses an unknown standard at queue time and stores nothing', function (string $method) {
        expect(fn () => $this->uploadService->{$method}($this->invoice, ['standard' => 'ubl']))
            ->toThrow(InvalidArgumentException::class);

        expect(EfacturaUpload::count())->toBe(0);
    })->with(['queueUpload', 'queueB2CUpload']);
});

describe('re-uploading after a failure', function () {
    it('reuses the existing row so the model keeps exactly one upload', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update([
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Validation,
            'errors' => ['Bad XML'],
        ]);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->id)->toBe($first->id)
            ->and($second->status)->toBe(UploadStatus::Pending)
            ->and($second->failure_reason)->toBeNull()
            ->and($second->errors)->toBeNull();

        expect(EfacturaUpload::count())->toBe(1);
    });

    it('applies the new options when re-queueing', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Failed, 'failure_reason' => FailureReason::Validation]);

        $second = $this->uploadService->queueUpload($this->invoice, ['standard' => 'CII', 'extern' => true]);

        expect($second->id)->toBe($first->id)
            ->and($second->standard)->toBe('CII')
            ->and($second->is_extern)->toBeTrue();
    });

    it('keeps the morphOne relation pointing at the live upload', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Failed, 'failure_reason' => FailureReason::Validation]);

        $this->uploadService->queueUpload($this->invoice);

        expect($this->invoice->fresh()->efacturaUpload->status)->toBe(UploadStatus::Pending);
    });

    /**
     * The legal guard: an indeterminate upload may ALREADY be filed at ANAF. Silently
     * re-queueing it here would double-file it, bypassing the whole reconciliation
     * path. Refuse loudly and make the operator resolve it.
     */
    it('refuses to re-queue an upload whose delivery is indeterminate', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update([
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Indeterminate,
        ]);

        expect(fn () => $this->uploadService->queueUpload($this->invoice))
            ->toThrow(DuplicateUploadException::class, 'indeterminate');

        expect(EfacturaUpload::count())->toBe(1);
        expect($first->fresh()->status)->toBe(UploadStatus::Failed);
    });

    /**
     * The hint offered a bare --not-filed, which resolveIndeterminateAsNotFiled() refuses for
     * an upload ANAF gave an index.
     */
    it('suggests --filed with its index, or --not-filed --despite-index, for an indexed indeterminate upload', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update([
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Indeterminate,
            'upload_index' => '5001130255',
        ]);

        try {
            $this->uploadService->queueUpload($this->invoice);
            $this->fail('Expected DuplicateUploadException');
        } catch (DuplicateUploadException $e) {
            expect($e->getMessage())->toContain("--filed={$first->id} --index=5001130255")
                ->toContain("--not-filed={$first->id} --despite-index")
                ->not->toContain("--not-filed={$first->id}`");
        }
    });

    // ANAF assigns digits only: an index kept from an unreadable answer is not offered as --index.
    it('suggests no unusable index for an indeterminate upload', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update([
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Indeterminate,
            'upload_index' => 'ABC-123',
        ]);

        expect(fn () => $this->uploadService->queueUpload($this->invoice))
            ->toThrow(fn (DuplicateUploadException $e) => expect($e->getMessage())
                ->toContain("--filed={$first->id} --index=<index_incarcare as shown in SPV>")
                ->not->toContain('--index=ABC-123'));
    });

    /**
     * The recycled row kept the old attempt's counters, so its new response was never
     * downloaded (3.x stopped after three response tries); now it would start at the old
     * attempt's backoff.
     */
    it('starts the new attempt with fresh download and status counters', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update([
            'status' => UploadStatus::Failed,
            'failure_reason' => FailureReason::Validation,
            'download_id' => '9001',
            'upload_index' => '5001130255',
            'uploaded_at' => now(),
            'response_path' => 'efactura/responses/old.zip',
            'response_verification' => ResponseVerification::Verified,
            'processed_at' => now(),
            'next_poll_at' => now()->addHour(),
            'response_attempts' => 3,
            'response_failed_at' => now(),
            'status_failures' => 2,
        ]);

        $second = $this->uploadService->queueUpload($this->invoice);

        expect($second->response_attempts)->toBe(0)
            ->and($second->response_failed_at)->toBeNull()
            ->and($second->status_failures)->toBe(0)
            ->and($second->download_id)->toBeNull()
            ->and($second->upload_index)->toBeNull()
            ->and($second->uploaded_at)->toBeNull()
            ->and($second->response_path)->toBeNull()
            ->and($second->response_verification)->toBeNull()
            ->and($second->processed_at)->toBeNull()
            ->and($second->next_poll_at)->toBeNull();
    });

    /**
     * The recycle was an unguarded update of the row as read. A worker that re-drove it
     * in between (here: claimed it for transmission) had its in-flight row reset to
     * Pending, and the next worker filed the invoice a second time.
     */
    it('does not recycle a failed row another worker re-drove after it was read', function () {
        $first = $this->uploadService->queueUpload($this->invoice);
        $first->update(['status' => UploadStatus::Failed, 'failure_reason' => FailureReason::Validation]);

        $fired = false;
        EfacturaUpload::retrieved(function (EfacturaUpload $upload) use (&$fired) {
            if ($fired) {
                return;
            }

            $fired = true;
            DB::table('efactura_uploads')->where('id', $upload->id)
                ->update(['status' => UploadStatus::Uploading->value, 'failure_reason' => null]);
        });

        $this->uploadService->queueUpload($this->invoice);

        expect($fired)->toBeTrue()
            ->and($first->fresh()->status)->toBe(UploadStatus::Uploading);
    });
});

describe('the create/constraint race inside a caller transaction', function () {
    /**
     * When queueUpload runs inside a caller's OWN transaction, recovering from the
     * race must not break that transaction. On Postgres a failed statement poisons
     * the ENTIRE transaction — every later query, including queueFor()'s own
     * findExisting re-read AND anything the caller does afterwards, throws "current
     * transaction is aborted". queueFor() therefore wraps its insert in
     * withSavepointIfNeeded(): inside a transaction it opens a SAVEPOINT and rolls
     * back only to it, leaving the caller's transaction usable.
     *
     * A separate committed winner also tests whether MariaDB can recover a row newer
     * than the caller's repeatable-read snapshot. When MariaDB's snapshot isolation
     * reports a write conflict (1020), Laravel retries the caller's whole transaction.
     */
    it('leaves the caller transaction usable after recovering from the race', function () {
        raceWinnerTest($this, function () {
            // The caller owns the transaction; queueUpload runs inside it and, on
            // recovery, must not leave it poisoned.
            $result = DB::transaction(function () {
                $upload = $this->uploadService->queueUpload($this->invoice);

                // The proof: a write issued AFTER the recovered violation, still
                // inside the same transaction. On a poisoned Postgres transaction
                // this second statement throws "current transaction is aborted".
                $this->invoice->update(['number' => 'INV-POST-RACE']);

                return $upload;
            }, attempts: 3);

            expect($result->uploadable_id)->toBe($this->invoice->id)
                ->and(EfacturaUpload::count())->toBe(1)
                ->and($this->invoice->fresh()->number)->toBe('INV-POST-RACE');
        });
    });
});

describe('MariaDB repeatable-read admission', function () {
    it('reuses a newly committed pending upload under an older admission snapshot', function (bool $changeIssuer, int $attempts, bool $b2c) {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Exercises MariaDB repeatable-read recovery after a committed competing admission.');
        }
        $this->freezeSecond();
        Http::fake();
        $originalCui = $changeIssuer ? '87654321' : '99999999';
        raceWinnerTest($this, function () use ($changeIssuer, $attempts, $b2c, $originalCui) {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
            $runs = 0;
            $admit = function () use (&$runs, $b2c) {
                $runs++;

                return $b2c ? $this->uploadService->queueB2CUpload($this->invoice) : $this->uploadService->queueUpload($this->invoice);
            };
            $refused = $changeIssuer && $attempts === 1;
            if ($refused) {
                expect(fn () => DB::transaction($admit, $attempts))->toThrow(function (DeadlockException $e) {
                    expect((string) $e->getCode())->toBe('40001');
                });
            } else {
                $accepted = DB::transaction($admit, $attempts);
                expect($accepted->isPending())->toBeTrue()->and($accepted->is_b2c)->toBe($b2c);
            }

            $row = EfacturaUpload::sole();
            expect($runs)->toBe($changeIssuer && !$refused ? 2 : 1)
                ->and($row->uploadable_id)->toBe($this->invoice->id)
                ->and($row->token->cui)->toBe($refused ? $originalCui : $this->invoice->cui)
                ->and($row->is_b2c)->toBe(!$refused && $b2c);
            Http::assertNothingSent();
        }, pendingIssuer: $originalCui);
    })->with([
        'one-attempt transfer preserves its winner' => [true, 1, true],
        'retried transfer applies its new options' => [true, 3, true],
        'same issuer and unchanged options' => [false, 1, false],
        'same issuer and different options' => [false, 1, true],
    ]);
});
