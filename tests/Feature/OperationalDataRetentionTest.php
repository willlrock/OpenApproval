<?php

use App\Models\ApprovalRequest;
use App\Models\TelegramBroadcast;
use App\Services\OperationalDataRetention;
use App\Services\RequestEffects;
use App\Services\TelegramFileCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->actor = makeUserWithRole('superadmin');
    $this->record = ApprovalRequest::create(['name' => 'Keep business history', 'type' => 'approval', 'status' => 'approved', 'project_id' => makeProject()->id, 'applicant_id' => $this->actor->id]);
    $this->oldEffect = DB::table('request_effects')->insertGetId(['approval_request_id' => $this->record->id, 'revision' => 1, 'event' => 'paid', 'payload' => json_encode(['private' => 'old payload']), 'completed_steps' => '["pdf"]', 'completed_at' => now()->subDays(366), 'created_at' => now()->subDays(367), 'updated_at' => now()->subDays(366)]);
    $this->pendingEffect = DB::table('request_effects')->insertGetId(['approval_request_id' => $this->record->id, 'revision' => 1, 'event' => 'pending-event', 'payload' => '{"retry":true}', 'completed_steps' => '["pdf"]', 'completed_at' => null, 'created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400)]);
    DB::table('request_creation_notifications')->insert(['approval_request_id' => $this->record->id, 'revision' => 1, 'completed_steps' => '["message"]', 'delivered_at' => now()->subDays(366), 'created_at' => now()->subDays(367)]);
    foreach ([31, 29] as $days) {
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Test', 'failed_at' => now()->subDays($days)]);
    }
    DB::table('web_password_recoveries')->insert(['user_id' => $this->actor->id, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->subMinute()]);
    $this->broadcast = TelegramBroadcast::create(['created_by' => $this->actor->id, 'admin_chat_id' => 1, 'text' => 'Old broadcast', 'recipients' => [], 'status' => 'completed', 'report_sent_at' => now()->subDays(91)]);
    $this->unfinished = TelegramBroadcast::create(['created_by' => $this->actor->id, 'admin_chat_id' => 1, 'text' => 'Unfinished', 'recipients' => [], 'status' => 'sending', 'report_sent_at' => null]);
});

test('dry run leaves all candidates and business records intact', function () {
    $this->artisan('operations:prune')->expectsOutputToContain('Dry run')->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(2)->and(DB::table('web_password_recoveries')->count())->toBe(1)
        ->and(DB::table('request_effects')->where('id', $this->oldEffect)->value('payload'))->toContain('private')
        ->and($this->broadcast->fresh())->not->toBeNull()->and($this->record->fresh())->not->toBeNull();
});

test('applied retention removes only expired rows and preserves terminal delivery keys', function () {
    $this->artisan('operations:prune --apply')->expectsOutputToContain('Approved retention applied')->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(1)->and(DB::table('web_password_recoveries')->count())->toBe(0)
        ->and($this->broadcast->fresh())->toBeNull()->and($this->unfinished->fresh())->not->toBeNull()->and($this->record->fresh())->not->toBeNull();
    $effect = DB::table('request_effects')->find($this->oldEffect);
    expect(json_decode($effect->payload, true))->toBe([])->and($effect->completed_at)->not->toBeNull()->and($effect->event)->toBe('paid')
        ->and(DB::table('request_effects')->where('id', $this->pendingEffect)->value('payload'))->toContain('retry')
        ->and(DB::table('request_creation_notifications')->value('delivered_at'))->not->toBeNull();
    app(RequestEffects::class)->record($this->record, 'paid', ['should' => 'not redeliver']);
    expect(DB::table('request_effects')->where('event', 'paid')->count())->toBe(1);
    expect(app(OperationalDataRetention::class)->run(true)['compacted_effects'])->toBe(0);
});

test('active recovery tokens and unreported completed broadcasts are retained', function () {
    DB::table('web_password_recoveries')->update(['expires_at' => now()->addMinute()]);
    $this->broadcast->update(['report_sent_at' => null]);
    app(OperationalDataRetention::class)->run(true);
    expect(DB::table('web_password_recoveries')->count())->toBe(1)->and($this->broadcast->fresh())->not->toBeNull();
});

test('operational cleanup preserves issued documents and previous payment evidence regardless of age', function () {
    $this->travel(5)->years();
    $document = 'protocols/retained.pdf';
    $proof = 'payment_proofs/retained.pdf';
    foreach ([$document, $proof] as $path) {
        Storage::disk('local')->put($path, 'retained archive fixture');
    }
    $publisher = app(\App\Services\DocumentPublication::class);
    $publication = $publisher->prepare($this->record);
    $publisher->publish($publication, $document);
    app(\App\Services\RequestAuditTrail::class)->record($this->record, $this->actor, 'tranche_proof_replaced', ['payment_proof' => $proof]);
    $this->travel(10)->years();

    app(OperationalDataRetention::class)->run(true);

    Storage::disk('local')->assertExists([$document, $proof]);
    $this->assertDatabaseHas('document_publications', ['id' => $publication->id, 'pdf_path' => $document]);
    $this->assertDatabaseHas('request_audit_events', ['approval_request_id' => $this->record->id, 'event' => 'tranche_proof_replaced']);
});

test('expired cache is removed but active locks recent files attachments and temporary files survive', function () {
    $old = 'telegram-cache/'.str_repeat('a', 64);
    $held = 'telegram-cache/'.str_repeat('b', 64);
    $fresh = 'telegram-cache/'.str_repeat('c', 64);
    $paths = [$old, $held, $fresh, 'telegram-cache/unfinished.tmp', 'attachments/keep.pdf'];
    foreach ($paths as $path) {
        Storage::disk('local')->put($path, 'proof');
        touch(Storage::disk('local')->path($path), now()->subDays(31)->getTimestamp());
    }
    touch(Storage::disk('local')->path($fresh), now()->getTimestamp());
    $lock = Cache::lock('telegram-file:'.basename($held), 90);
    $lock->get();
    try {
        expect(app(TelegramFileCache::class)->pruneExpired(30, false)['files'])->toBe(2);
        expect(app(TelegramFileCache::class)->pruneExpired(30, true)['files'])->toBe(1);
        Storage::disk('local')->assertMissing($old);
        foreach (array_slice($paths, 1) as $path) {
            Storage::disk('local')->assertExists($path);
        }
    } finally {
        $lock->release();
    }
});

test('using a cached file refreshes retention age before a cleanup can remove it', function () {
    $fileId = 'cached_file_keep_123456';
    $path = 'telegram-cache/'.hash('sha256', $fileId);
    Storage::disk('local')->put($path, 'keep');
    touch(Storage::disk('local')->path($path), now()->subDays(40)->getTimestamp());
    expect(app(TelegramFileCache::class)->resolve($fileId))->toBe($path);
    expect(app(TelegramFileCache::class)->pruneExpired(30, true)['files'])->toBe(0);
    Storage::disk('local')->assertExists($path);
});

test('cleanup bounds each table and a simultaneous command skips without taking another owner lock', function () {
    config(['retention.max_rows_per_run' => 1, 'retention.batch_size' => 1]);
    DB::table('failed_jobs')->update(['failed_at' => now()->subDays(40)]);
    app(OperationalDataRetention::class)->run(true);
    expect(DB::table('failed_jobs')->count())->toBe(1);
    $lock = Cache::lock('operations:retention', 900);
    $lock->get();
    try {
        $this->artisan('operations:prune --apply')->expectsOutputToContain('already running')->assertSuccessful();
    } finally {
        $lock->release();
    }
    expect(DB::table('failed_jobs')->count())->toBe(1);
});
