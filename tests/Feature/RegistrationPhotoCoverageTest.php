<?php

use App\Services\SignatureCleanerService;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->actor = makeUserWithRole('requester', ['account_status' => 'new']);
});
test('registration downloads cleans previews and confirms a signature after either successful cleaning or fallback', function (bool $clean) {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Photo Registrant';
    $dialog->phone = '+998900000981';
    $dialog->title = null;
    Storage::disk('local')->put('cache/photo.jpg', 'photo-bytes');
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->andReturn('cache/photo.jpg');
    $this->mock(SignatureCleanerService::class)->shouldReceive('clean')->andReturnUsing(function ($input, $output) use ($clean) {
        if ($clean) {
            file_put_contents($output, 'clean-bytes');
        }

        return $clean;
    });
    $photo = new \SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
    $photo->file_id = 'photo';
    $state->photo = [$photo];
    $dialog->handleSignature($bot);
    if (! $clean) {
        expect($state->photos)->toBeEmpty();
        $dialog->handleSignature($bot);
    }
    expect($dialog->recordedStep)->toBe('handleTitle')->and($state->photos)->toBeEmpty();
    dialogInput($dialog, $bot, $state, 'handleTitle', 'Test position');
    expect($dialog->recordedStep)->toBe('handleConfirm')->and($state->photos)->toHaveCount(1);
    $keyboard = collect($state->photos[0])->first(
        fn ($argument) => $argument instanceof \SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup
    );
    $confirm = $keyboard->inline_keyboard[0][0]->callback_data;
    expect($confirm)->toStartWith('reg:confirm:');
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: $confirm);
    expect($this->actor->fresh()->account_status)->toBe('pending')->and(Storage::disk('local')->get($this->actor->fresh()->signature_path))->toBe($clean ? 'clean-bytes' : 'photo-bytes');
})->with([true, false]);
test('signature download failure permits resubmission without changing registration', function () {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->andThrow(new RuntimeException('Telegram unavailable'));
    $photo = new \SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
    $photo->file_id = 'photo';
    $state->photo = [$photo];
    $dialog->handleSignature($bot);
    expect($dialog->signatureAttempts)->toBe(1)->and($dialog->signature_clean_path)->toBeNull()->and($this->actor->fresh()->account_status)->toBe('new');
});
test('registration accepts only own well formed unclaimed phone contacts', function (string $case) {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->title = null;
    $contact = new \SergiX44\Nutgram\Telegram\Types\Media\Contact;
    $contact->user_id = $case === 'foreign' ? 1 : $this->actor->telegram_id;
    $contact->phone_number = $case === 'short' ? '123' : '+998900000982';
    $state->contact = $contact;
    if ($case === 'taken') {
        makeUserWithRole('requester', ['phone' => '+998900000982']);
    }
    $dialog->handlePhone($bot);
    expect($dialog->recordedStep)->toBe($case === 'valid' ? 'handleTitle' : null)->and($this->actor->fresh()->account_status)->toBe('new');
})->with(['valid', 'foreign', 'short', 'taken']);

test('registration notifies only approved active administrators and survives notification failure', function (string $adminState) {
    $admin = makeUserWithRole('admin', ['account_status' => $adminState === 'pending' ? 'pending' : 'approved', 'is_active' => $adminState !== 'inactive']);
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->full_name = 'New Employee';
    $dialog->phone = '+998900000983';
    $dialog->signature_clean_path = 'signatures/temp/preview.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'signature');
    $state->failPhoto = $adminState === 'failure';
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'reg:confirm');
    expect($this->actor->fresh()->account_status)->toBe('pending')->and($dialog->ended)->toBeTrue()->and(count($state->photos))->toBe($adminState === 'approved' ? 1 : 0);
})->with(['approved', 'pending', 'inactive', 'failure']);

test('signature re-registration replaces the reference only after storing the new signature', function () {
    $this->actor->update(['signature_path' => 'signatures/old.png', 'account_status' => 'pending']);
    Storage::disk('local')->put('signatures/old.png', 'old');
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Updated Employee';
    $dialog->phone = '+998900000984';
    $dialog->signature_clean_path = 'signatures/temp/preview.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'new');
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'reg:confirm');
    expect($this->actor->fresh()->signature_path)->not->toBe('signatures/old.png')->and(Storage::disk('local')->get($this->actor->fresh()->signature_path))->toBe('new');
});

test('registration cancellation removes its temporary signature without changing the account', function (string $method) {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->signature_clean_path = 'signatures/temp/cancelled.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
    dialogInput($dialog, $bot, $state, $method, '/cancel');
    expect($dialog->ended)->toBeTrue()->and(Storage::disk('local')->allFiles('signatures/temp'))->toBeEmpty()->and($this->actor->fresh()->account_status)->toBe('new');
})->with(['handleLanguage', 'handleFullName', 'handlePhone', 'handleTitle', 'handleSignature', 'handleConfirm']);
test('registration wizard handles invalid language name phone and confirmation input', function (string $method, string $text, ?string $callback) {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    dialogInput($dialog, $bot, $state, $method, $text, $callback);
    expect($this->actor->fresh()->account_status)->toBe('new')->and($dialog->full_name)->toBeNull();
})->with([['handleLanguage', 'Please start', null], ['handleLanguage', '', 'unrelated'], ['handleFullName', '', null], ['handleSignature', '', null], ['handleConfirm', 'Confirm?', null], ['handleConfirm', '', 'unrelated']]);
test('registration confirmation cannot replace an already approved account', function () {
    $this->actor->update(['account_status' => 'approved']);
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->signature_clean_path = 'signatures/temp/stale.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'reg:confirm');
    expect($dialog->ended)->toBeTrue()->and($this->actor->fresh()->account_status)->toBe('approved')->and(Storage::disk('local')->allFiles('signatures/temp'))->toBeEmpty();
});
test('registration falls back to a downloaded raw image when the cleaner throws', function () {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    Storage::disk('local')->put('cache/raw.jpg', 'raw image');
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->andReturn('cache/raw.jpg');
    $this->mock(SignatureCleanerService::class)->shouldReceive('clean')->andThrow(new RuntimeException('Cleaner failed'));
    $photo = new \SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
    $photo->file_id = 'photo';
    $state->photo = [$photo];
    $dialog->handleSignature($bot);
    $dialog->handleSignature($bot);
    expect($dialog->recordedStep)->toBe('handleConfirm')->and(Storage::disk('local')->get($dialog->signature_clean_path))->toBe('raw image');
});
test('registration cancellation remains successful when temporary storage cleanup fails', function () {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->signature_clean_path = 'signatures/temp/stale.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('Storage unavailable'));
    Storage::set('local', $disk);
    dialogInput($dialog, $bot, $state, 'handleConfirm', '/cancel');
    expect($dialog->ended)->toBeTrue();
});

test('registration rechecks phone ownership inside the save transaction', function () {
    [$bot,$state] = flowBot($this->actor);
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Race Registrant';
    $dialog->phone = '+998900000985';
    $dialog->signature_clean_path = 'signatures/temp/race.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
    $real = Storage::disk('local');
    $phone = $dialog->phone;
    $disk = Mockery::mock($real)->makePartial();
    $disk->shouldReceive('move')->once()->andReturnUsing(function ($from, $to) use ($real, $phone) {
        makeUserWithRole('requester', ['phone' => $phone]);

        return $real->move($from, $to);
    });
    Storage::set('local', $disk);
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'reg:confirm');
    expect($this->actor->fresh()->account_status)->toBe('new')->and($this->actor->fresh()->signature_path)->toBeNull()->and($dialog->ended)->toBeTrue();
});
