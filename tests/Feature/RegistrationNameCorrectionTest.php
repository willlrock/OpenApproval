<?php

use App\Models\User;
use App\Services\SignatureCleanerService;
use App\Services\TelegramFileCache;
use App\Telegram\Conversations\RegisterUser;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

function registrationNameBot(User $user): FakeNutgram
{
    $sender = new TelegramUser;
    $sender->id = $user->telegram_id;
    $chat = new Chat;
    $chat->id = $sender->id;
    $bot = FakeNutgram::instance()->setCommonUser($sender)->setCommonChat($chat);
    app()->instance(Nutgram::class, $bot);
    require base_path('routes/telegram.php');

    return $bot;
}

class MissingRegistrationPreview extends RegisterUser
{
    public function start(Nutgram $bot, ?User $rejectedUser = null, bool $edit = false)
    {
        $this->phone = '998901234567';
        $this->title = 'Инженер';
        $this->signature_clean_path = 'signatures/temp/expired_clean.png';
        $this->next('handleFullName');
    }
}

test('the applicant can correct the name at the phone step and on the final review', function (string $lang) {
    Storage::fake('local')->put('signature.jpg', 'signature');
    $this->mock(TelegramFileCache::class)->shouldReceive('resolve')->once()->with('signature')->andReturn('signature.jpg');
    $this->mock(SignatureCleanerService::class)->shouldReceive('clean')->once()->andReturnUsing(function ($input, $output) {
        return copy($input, $output);
    });

    $applicant = makeUserWithRole('requester', ['account_status' => 'new', 'full_name' => null]);
    $bot = registrationNameBot($applicant);
    $review = [];
    $bot->getContainer()->get(ClientInterface::class)->getConfig('handler')->push(
        Middleware::mapRequest(function (RequestInterface $request) use (&$review) {
            if ($request->getUri()->getPath() === 'sendPhoto') {
                $review = FakeNutgram::getActualData($request);
                $review['reply_markup'] = json_decode($review['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
            }

            return $request;
        })
    );

    $bot->hearText('/start')->reply();
    $bot->hearCallbackQueryData('lang:'.$lang)->reply();
    $bot->hearText('Иван Опечаткин')->reply();
    $phonePrompt = FakeNutgram::getActualData($bot->getRequestHistory()[0]['request']);
    expect($phonePrompt['text'])->toContain('Иван Опечаткин')
        ->and($phonePrompt['reply_markup']['keyboard'][1][0]['text'])->toBe(__('bot.reg_edit_name_btn', [], $lang));

    $bot->hearText(__('bot.reg_edit_name_btn', [], $lang))->reply()
        ->assertReplyText(__('bot.reg_correct_name_prompt', [], $lang));
    $bot->hearText('Иван')->reply()->assertReplyText(__('bot.reg_invalid_name', [], $lang));
    $bot->hearText('Иван Петров')->reply();
    $bot->hearText('+998901234567')->reply();
    $bot->hearText(str_repeat('А', 101))->reply();
    $bot->hearText('  Инженер <смены>  ')->reply();
    $bot->hearMessage(['photo' => [['file_id' => 'signature', 'file_unique_id' => 'signature', 'width' => 100, 'height' => 100]]])->reply();
    $original = $review;
    expect($original['caption'])->toContain('Иван Петров');
    $confirm = $original['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    $edit = $original['reply_markup']['inline_keyboard'][1][0]['callback_data'];
    $bot->hearCallbackQueryData($edit)->reply()->assertReplyText(__('bot.reg_correct_name_prompt', [], $lang), 1);
    $bot->hearCallbackQueryData($confirm)->reply()
        ->assertReply('answerCallbackQuery', ['text' => __('bot.reg_review_expired', [], $lang)]);
    $bot->hearText('Иван & Петров')->reply();
    $updated = $review;
    expect($updated['caption'])->toContain('Иван &amp; Петров', '998901234567', 'Инженер &lt;смены&gt;');
    $bot->hearCallbackQueryData($confirm)->reply()
        ->assertReply('answerCallbackQuery', ['text' => __('bot.reg_review_expired', [], $lang)]);
    expect($applicant->fresh()->account_status)->toBe('new');

    $bot->hearCallbackQueryData($updated['reply_markup']['inline_keyboard'][2][0]['callback_data'])->reply()
        ->assertReplyText(__('bot.reg_title_step', [], $lang), 1);
    $bot->hearText('Инженер <смены>')->reply();
    $bot->hearCallbackQueryData($review['reply_markup']['inline_keyboard'][0][0]['callback_data'])->reply();
    $applicant->refresh();
    expect($applicant->full_name)->toBe('Иван & Петров')
        ->and($applicant->account_status)->toBe('pending')
        ->and($applicant->title)->toBe('Инженер <смены>')
        ->and($applicant->phone)->toBe('998901234567');
    expect(Storage::disk('local')->get($applicant->signature_path))->toBe('signature');
})->with(['ru', 'en']);

test('an admin can correct a submitted name independently of approval and credentials', function () {
    $admin = makeUserWithRole('admin');
    $applicant = makeUserWithRole('requester', [
        'account_status' => 'pending',
        'phone' => '+998901234567',
        'signature_path' => 'signatures/applicant.png',
    ]);
    $url = route('users.name.update', $applicant->id);
    $this->actingAs($admin)->patch($url, ['full_name' => '   '])->assertSessionHasErrors('full_name');
    $this->patch($url, ['full_name' => str_repeat('А', 256)])->assertSessionHasErrors('full_name');
    $this->patch($url, [
        'full_name' => '  Иван Петров  ',
        'account_status' => 'approved',
        'role_id' => $admin->role_id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $updated = $applicant->fresh();
    expect($updated->full_name)->toBe('Иван Петров')
        ->and($updated->account_status)->toBe('pending')
        ->and($updated->role_id)->toBe($applicant->role_id)
        ->and($updated->telegram_id)->toBe($applicant->telegram_id)
        ->and($updated->phone)->toBe($applicant->phone)
        ->and($updated->signature_path)->toBe($applicant->signature_path)
        ->and($updated->password)->toBeNull();
});

test('name changes respect admin access and superadmin protection', function () {
    $admin = makeUserWithRole('admin');
    $user = makeUserWithRole('requester');
    $protected = makeUserWithRole('superadmin');
    $this->actingAs($user)->patch(route('users.name.update', $user->id), ['full_name' => 'Иван Петров'])->assertForbidden();
    $this->actingAs($admin)->patch(route('users.name.update', $protected->id), ['full_name' => 'Иван Петров'])->assertForbidden();
    $this->put(route('users.update', $protected->id), ['full_name' => 'Иван Петров'])->assertForbidden();
    expect($protected->fresh()->full_name)->toBe($protected->full_name);
});

test('the user editor corrects only the name of a peer admin or applicant', function () {
    $admin = makeUserWithRole('admin');
    $peer = makeUserWithRole('admin', ['password' => null]);
    $applicant = makeUserWithRole('requester', ['account_status' => 'pending', 'password' => null]);

    foreach ([$peer, $applicant] as $target) {
        $this->actingAs($admin)->put(route('users.update', $target->id), [
            'full_name' => 'Иван Петров',
            'title' => $target->title,
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'ФИО сохранено')->assertSessionMissing('temporary_credential');

        $updated = $target->fresh();
        expect($updated->full_name)->toBe('Иван Петров')
            ->and($updated->account_status)->toBe($target->account_status)
            ->and($updated->password)->toBeNull();
    }
});

test('the user editor can correct an approved account name', function () {
    $admin = makeUserWithRole('admin');
    $user = makeUserWithRole('requester', ['password' => 'existing-credential']);
    $this->actingAs($admin)->put(route('users.update', $user->id), [
        'full_name' => 'Иван Петров',
        'role' => 'requester',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($user->fresh()->full_name)->toBe('Иван Петров')
        ->and($user->fresh()->password)->toBe($user->password);
});

test('the name-only action can correct a peer admin without changing access', function () {
    $admin = makeUserWithRole('admin');
    $peer = makeUserWithRole('admin', ['password' => 'existing-credential']);
    $project = makeProject();
    $peer->projects()->attach($project);

    $this->actingAs($admin)->patch(route('users.name.update', $peer->id), [
        'full_name' => 'Иван Петров',
        'is_active' => false,
        'project_ids' => [],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $updated = $peer->fresh();
    expect($updated->full_name)->toBe('Иван Петров')
        ->and($updated->isApproved())->toBeTrue()
        ->and($updated->role)->toBe('admin')
        ->and($updated->password)->toBe($peer->password)
        ->and($updated->projects()->pluck('projects.id')->all())->toBe([$project->id]);
});

test('the Telegram admin can rename an approved user from the user card', function () {
    $admin = makeUserWithRole('admin');
    $user = makeUserWithRole('requester', ['full_name' => 'Иван Опечаткин']);
    $bot = registrationNameBot($admin);

    $bot->hearText('/admin')->reply();
    $bot->hearCallbackQueryData('adm:manage_pool')->reply();
    $bot->hearCallbackQueryData('pool_edit:'.$user->id)->reply();
    $card = FakeNutgram::getActualData($bot->getRequestHistory()[1]['request']);
    $button = collect($card['reply_markup']['inline_keyboard'])->flatten(1)
        ->firstWhere('text', __('bot.reg_edit_name_btn', [], 'ru'));
    expect($button['callback_data'])->toBe('user_rename:'.$user->id);

    $bot->hearCallbackQueryData($button['callback_data'])->reply()
        ->assertReplyText(__('bot.adm_rename_prompt', ['name' => 'Иван Опечаткин'], 'ru'), 1);
    $bot->hearText(str_repeat('А', 256))->reply();
    expect($user->fresh()->full_name)->toBe('Иван Опечаткин');

    $bot->hearText('Иван Петров')->reply()->assertReplyText(__('bot.adm_name_saved', [], 'ru'));
    expect($user->fresh()->full_name)->toBe('Иван Петров')
        ->and($user->fresh()->isApproved())->toBeTrue();
});

test('a Telegram rename callback cannot bypass role protection', function () {
    $admin = makeUserWithRole('admin');
    $protected = makeUserWithRole('superadmin');
    $bot = registrationNameBot($admin);

    $bot->hearCallbackQueryData('user_rename:'.$protected->id)->reply()
        ->assertReplyText(__('bot.cb_no_permission', [], 'ru'), 1);
    $bot->assertNoConversation($admin->telegram_id, $admin->telegram_id);
    expect($protected->fresh()->full_name)->toBe($protected->full_name);
});

test('an interrupted Telegram name correction leaves the account intact', function (string $reason) {
    $admin = makeUserWithRole('admin');
    $telegramId = $admin->telegram_id;
    $user = makeUserWithRole('requester');
    $bot = registrationNameBot($admin);
    $bot->hearCallbackQueryData('user_rename:'.$user->id)->reply();
    $bot->hearCallbackQueryData('reg:confirm:old')->reply()->assertCalled('answerCallbackQuery');

    if ($reason === 'cancelled') {
        $bot->hearText('Отмена')->reply()->assertReplyText(__('bot.op_cancelled', [], 'ru'));
    } else {
        $admin->update($reason === 'detached' ? ['telegram_id' => null] : ['role_id' => $user->role_id]);
        $bot->hearText('Иван Петров')->reply()->assertReplyText(__('bot.cb_no_permission', [], 'ru'));
    }

    $bot->assertNoConversation($telegramId, $telegramId);
    expect($user->fresh()->full_name)->toBe($user->full_name);
})->with(['cancelled', 'detached', 'demoted']);

test('correcting a registration name asks for a new photo if the temporary preview is gone', function () {
    Storage::fake('local');
    $applicant = makeUserWithRole('requester', ['account_status' => 'new']);
    $bot = registrationNameBot($applicant);
    $registration = new MissingRegistrationPreview;
    $bot->onCommand('registration_preview_test', fn (Nutgram $bot) => $registration($bot));
    $bot->hearText('/registration_preview_test')->reply();
    $bot->hearText('Иван Петров')->reply()->assertReplyText(__('bot.reg_signature_step', [], 'ru'));

    expect($applicant->fresh()->account_status)->toBe('new');
});

test('a Telegram registration notification can open the name editor without approving the applicant', function () {
    $admin = makeUserWithRole('admin');
    $applicant = makeUserWithRole('requester', ['account_status' => 'pending']);
    $bot = registrationNameBot($admin);
    $registration = new class extends RegisterUser
    {
        public function notifyAdmins(Nutgram $bot, User $user): void
        {
            parent::notifyAdmins($bot, $user);
        }
    };
    $registration->notifyAdmins($bot, $applicant);
    $notification = FakeNutgram::getActualData($bot->getRequestHistory()[0]['request']);
    $button = $notification['reply_markup']['inline_keyboard'][1][0]['callback_data'];
    expect($button)->toBe('user_rename:'.$applicant->id);

    $bot->hearCallbackQueryData($button)->reply();
    $bot->hearText('Иван Петров')->reply()->assertReplyText(__('bot.adm_name_saved', [], 'ru'));
    expect($applicant->fresh()->full_name)->toBe('Иван Петров')
        ->and($applicant->fresh()->account_status)->toBe('pending');
});

test('an applicant can fix a rejection and resubmit the same account with their existing signature', function () {
    Storage::fake('local')->put('signatures/user_original_clean.png', 'original signature');
    $admin = makeUserWithRole('admin');
    $applicant = makeUserWithRole('requester', [
        'account_status' => 'pending',
        'full_name' => 'Иван Петров',
        'phone' => '998901234567',
        'title' => 'Стажёр',
        'signature_path' => 'signatures/user_original_clean.png',
        'lang' => 'en',
    ]);
    $applicant->forceFill(['registration_token' => '0123456789abcdef'])->save();
    $adminBot = registrationNameBot($admin);

    $adminBot->hearCallbackQueryData('reg_approve:'.$applicant->id)->reply();
    expect($applicant->fresh()->account_status)->toBe('pending');
    $adminBot->hearCallbackQueryData('reg_reject:'.$applicant->id.':'.$applicant->registration_token)->reply();
    $reasonPrompt = FakeNutgram::getActualData($adminBot->getRequestHistory()[1]['request']);
    $reasonButtons = $reasonPrompt['reply_markup']['inline_keyboard'];
    expect(array_column(array_column($reasonButtons, 0), 'text'))->toBe(array_values(\App\Services\RegistrationReview::reasonLabels('ru')));
    $deny = $reasonButtons[2][0]['callback_data'];

    $adminBot->hearCallbackQueryData($deny)->reply();
    $applicant->refresh();
    expect($applicant->isRejected())->toBeTrue()
        ->and($applicant->registration_rejection_reason)->toBe('title');
    $notification = FakeNutgram::getActualData($adminBot->getRequestHistory()[0]['request']);
    expect($notification['text'])->toContain(__('bot.reg_reason_title', [], 'en'));
    $actions = $notification['reply_markup']['inline_keyboard'];
    expect($actions[0][0]['text'])->toBe(__('bot.reg_edit_application_btn', [], 'en'))
        ->and($actions[1][0]['text'])->toBe(__('bot.reg_reapply_btn', [], 'en'));

    $applicantBot = registrationNameBot($applicant);
    $applicantBot->hearText('/start')->reply();
    $reminder = FakeNutgram::getActualData($applicantBot->getRequestHistory()[0]['request']);
    expect($reminder['text'])->toBe($notification['text']);
    $applicantBot->hearCallbackQueryData($actions[1][0]['callback_data'])->reply()
        ->assertReplyText(__('bot.reg_start_form', [], 'en'), 1);
    $applicantBot->hearCallbackQueryData($actions[0][0]['callback_data'])->reply()
        ->assertReplyText(__('bot.reg_title_step', [], 'en'), 1);

    $review = [];
    $applicantBot->getContainer()->get(ClientInterface::class)->getConfig('handler')->push(
        Middleware::mapRequest(function (RequestInterface $request) use (&$review) {
            if ($request->getUri()->getPath() === 'sendPhoto') {
                $review = FakeNutgram::getActualData($request);
            }

            return $request;
        })
    );
    $applicantBot->hearText('Инженер смены')->reply();
    $keyboard = json_decode($review['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    expect($review['caption'])->toContain('Инженер смены', $applicant->full_name, $applicant->phone)
        ->and($applicant->fresh()->isRejected())->toBeTrue();
    $applicantBot->hearCallbackQueryData($keyboard['inline_keyboard'][0][0]['callback_data'])->reply();

    $updated = $applicant->fresh();
    expect($updated->isPending())->toBeTrue()
        ->and($updated->title)->toBe('Инженер смены')
        ->and($updated->signature_path)->toBe($applicant->signature_path)
        ->and($updated->registration_token)->not->toBe($applicant->registration_token)
        ->and($updated->registration_rejection_reason)->toBeNull();
    Storage::disk('local')->assertExists($updated->signature_path);

    app()->instance(Nutgram::class, $adminBot);
    $adminBot->hearCallbackQueryData($deny)->reply()
        ->assertReply('answerCallbackQuery', ['text' => __('bot.reg_review_expired', [], 'ru')]);
    expect($applicant->fresh()->isPending())->toBeTrue();
});

test('the rejection opens the field that needs correction', function (string $reason, string $prompt) {
    Storage::fake('local')->put('signatures/user_original.png', 'signature');
    $applicant = makeUserWithRole('requester', [
        'account_status' => 'rejected',
        'phone' => '998901234567',
        'title' => 'Инженер',
        'signature_path' => 'signatures/user_original.png',
    ]);
    $applicant->forceFill([
        'registration_token' => '0123456789abcdef',
        'registration_rejection_reason' => $reason,
    ])->save();

    $bot = registrationNameBot($applicant);
    $bot->hearCallbackQueryData('reg_fix:0123456789abcdef')->reply();
    $message = FakeNutgram::getActualData($bot->getRequestHistory()[1]['request']);
    expect($message['text'])->toContain(__($prompt, [], 'ru'))
        ->and($applicant->fresh()->isRejected())->toBeTrue();
})->with([
    ['name', 'bot.reg_correct_name_prompt'],
    ['phone', 'bot.reg_phone_step'],
    ['signature', 'bot.reg_signature_step'],
]);

test('an admin can reject a non-employee without allowing self-service resubmission', function (string $lang, ?string $token) {
    $admin = makeUserWithRole('admin');
    $applicant = makeUserWithRole('requester', ['account_status' => 'pending', 'lang' => $lang]);
    $applicant->forceFill(['registration_token' => $token])->save();
    $adminBot = registrationNameBot($admin);
    $reject = 'reg_reject:'.$applicant->id.($token === null ? '' : ':'.$token);

    $adminBot->hearCallbackQueryData($reject)->reply();
    $prompt = FakeNutgram::getActualData($adminBot->getRequestHistory()[1]['request']);
    $buttons = array_column(array_column($prompt['reply_markup']['inline_keyboard'], 0), 'callback_data', 'text');
    $deny = $buttons[__('bot.reg_reason_nonemployee', [], 'ru')];
    $adminBot->hearCallbackQueryData($deny)->reply()
        ->assertReply('answerCallbackQuery', ['text' => __('bot.cb_user_rejected_toast', [], 'ru')], 1);

    $applicant->refresh();
    expect($applicant->isRejected())->toBeTrue()
        ->and($applicant->registration_rejection_reason)->toBe('nonemployee')
        ->and($applicant->registration_token)->not->toBe($token);
    $notification = FakeNutgram::getActualData($adminBot->getRequestHistory()[0]['request']);
    expect($notification['chat_id'])->toBe($applicant->telegram_id)
        ->and(strip_tags($notification['text']))->toBe(__('bot.reg_rejected_nonemployee', [], $lang))
        ->and($notification['reply_markup'] ?? null)->toBeNull();

    $applicantBot = registrationNameBot($applicant);
    $applicantBot->hearText('/start')->reply();
    $reminder = FakeNutgram::getActualData($applicantBot->getRequestHistory()[0]['request']);
    expect($reminder['text'])->toBe($notification['text'])
        ->and($reminder['reply_markup'] ?? null)->toBeNull();

    foreach (['reg_fix:'.$applicant->registration_token, 'reg_restart:'.$applicant->registration_token, 'reg:reapply'] as $callback) {
        $applicantBot->hearCallbackQueryData($callback)->reply()
            ->assertReply('answerCallbackQuery', ['text' => __('bot.reg_review_expired', [], $lang)]);
        expect($applicantBot->getRequestHistory())->toHaveCount(1);
    }
    expect($applicant->fresh()->isRejected())->toBeTrue();
})->with([
    'current Russian registration' => ['ru', '0123456789abcdef'],
    'legacy English registration' => ['en', null],
]);
