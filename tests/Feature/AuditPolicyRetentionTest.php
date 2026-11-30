<?php

use App\Models\RequestDraft;
use App\Services\DeadlineNotifier;
use App\Services\RequestDraftLimits;
use App\Services\RequestDraftRetention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    seedRoles();
    $this->author = makeUserWithRole('requester');
    $this->withoutVite();
});

test('the active draft quota applies across regular and management drafts', function () {
    $this->actingAs($this->author);
    for ($index = 0; $index < RequestDraftLimits::COUNT; $index++) {
        $this->post(route('request-drafts.store'))->assertRedirect()->assertSessionHasNoErrors();
    }
    $this->post(route('management-drafts.store'))->assertSessionHasErrors('draft');
    expect(RequestDraft::count())->toBe(RequestDraftLimits::COUNT);
});

test('draft attachments share the storage limit across different drafts', function () {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'payload' => []]);
    $draft->files()->create(['name' => 'previous.pdf', 'path' => 'drafts/previous.pdf', 'file_type' => 'pdf']);
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('exists')->with('drafts/previous.pdf')->andReturnTrue();
    $disk->shouldReceive('size')->with('drafts/previous.pdf')->andReturn(RequestDraftLimits::BYTES);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(fn () => DB::transaction(fn () => app(RequestDraftLimits::class)->assertStorage($this->author->id, 1)))
        ->toThrow(ValidationException::class);
});

test('expiration warns once and waits seven days before removing a stale draft', function () {
    $spy = fakeBot();
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'payload' => []]);
    $draft->forceFill(['updated_at' => now()->subDays(91)])->save();
    $retention = app(RequestDraftRetention::class);
    $notifier = app(DeadlineNotifier::class);
    $retention->run($notifier);
    $retention->run($notifier);
    expect($draft->fresh())->not->toBeNull()
        ->and($spy->messagesTo($this->author->telegram_id))->toHaveCount(1);
    $this->travel(7)->days();
    $retention->run($notifier);
    expect($draft->fresh())->toBeNull();
});

test('stale drafts survive failed or unavailable delivery and legacy warning timestamps', function (bool $linked) {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'payload' => []]);
    $draft->forceFill(['updated_at' => now()->subDays(100), 'expiration_warned_at' => now()->subDays(10)])->save();
    $telegramId = $this->author->telegram_id;
    if (! $linked) {
        $this->author->update(['telegram_id' => null]);
    }
    $failedBot = Mockery::mock(\SergiX44\Nutgram\Nutgram::class);
    $failedBot->shouldReceive('sendMessage')->times($linked ? 1 : 0)->andThrow(new RuntimeException('Telegram unavailable'));
    $retention = app(RequestDraftRetention::class);
    $retention->run(new DeadlineNotifier($failedBot));

    expect($draft->fresh()->expiration_warning_delivered_at)->toBeNull();
    $this->travel(8)->days();
    expect($draft->fresh())->not->toBeNull();

    $this->author->update(['telegram_id' => $telegramId]);
    fakeBot();
    $notifier = app(DeadlineNotifier::class);
    $retention->run($notifier);
    expect($draft->fresh()->expiration_warning_delivered_at)->not->toBeNull();
    $this->travel(6)->days();
    $retention->run($notifier);
    expect($draft->fresh())->not->toBeNull();
    $this->travel(1)->days();
    $retention->run($notifier);
    expect($draft->fresh())->toBeNull();
})->with([true, false]);
