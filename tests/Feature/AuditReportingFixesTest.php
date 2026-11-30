<?php

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\PdfGeneratorService;
use App\Services\PdfImport\PaymentRequestPdfParser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('personal and administrative Telegram statistics keep project currencies separate', function () {
    $admin = makeUserWithRole('superadmin');
    $project = makeProject('Mixed <currency> project');
    foreach ([['USD', 100], ['UZS', 1000000]] as [$currency, $amount]) {
        $request = ApprovalRequest::create([
            'applicant_id' => $admin->id, 'project_id' => $project->id, 'name' => $currency.' request',
            'type' => 'approval', 'status' => 'approved', 'currency' => $currency,
            'total_price' => $amount, 'transaction_type' => 'bank',
        ]);
        $request->approvals()->create(['approver_id' => $admin->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()]);
    }
    [$bot, $state] = flowBot($admin);
    $personal = flowDialog('requests');
    dialogInput($personal, $bot, $state, 'handleFilter', callback: 'filter:stats');
    $text = html_entity_decode(strip_tags(collect($state->messages)->pluck('text')->implode('')), ENT_QUOTES | ENT_HTML5);
    expect($text)->toContain('100.00 USD', '1 000 000.00 UZS', 'Mixed <currency> project')
        ->not->toContain('1 000 100.00');
    expect(end($state->messages)['reply_markup'])->not->toBeNull();

    $state->messages = [];
    $administrative = flowDialog('admin');
    dialogInput($administrative, $bot, $state, 'handleMainChoice', callback: 'adm:stats');
    $text = html_entity_decode(strip_tags(collect($state->messages)->pluck('text')->implode('')), ENT_QUOTES | ENT_HTML5);
    expect($text)->toContain('100.00 USD', '1 000 000.00 UZS', 'Mixed <currency> project: 2/2')
        ->not->toContain('1 000 100.00');
});

test('administrative reports paginate valid long values without losing text or exposing escaped markup', function (string $section) {
    $admin = makeUserWithRole('superadmin');
    $project = makeProject('Report project');
    $comment = str_repeat('α🙂', 400).' literal <b>user markup</b> & value';
    for ($i = 0; $i < 15; $i++) {
        $request = ApprovalRequest::create([
            'applicant_id' => $admin->id, 'project_id' => $project->id,
            'name' => str_repeat('Long request ', 18)." marker-{$i}", 'type' => 'approval',
            'status' => 'approved', 'currency' => 'USD', 'total_price' => 10,
        ]);
        $request->approvals()->create([
            'approver_id' => $admin->id, 'level' => 1, 'status' => 'approved',
            'action_date' => now(), 'comment' => $comment." log-marker-{$i}",
        ]);
    }
    [$bot, $state] = flowBot($admin);
    dialogInput(flowDialog('admin'), $bot, $state, 'handleMainChoice', callback: 'adm:'.$section);
    $text = '';
    foreach ($state->messages as $message) {
        $visible = html_entity_decode(strip_tags($message['text']), ENT_QUOTES | ENT_HTML5);
        expect(strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')) / 2)->toBeLessThanOrEqual(4096);
        $text .= $visible;
    }
    expect(count($state->messages))->toBeGreaterThan(2);
    if ($section === 'logs') {
        expect($text)->toContain($comment.' log-marker-0', $comment.' log-marker-14');
    } else {
        expect($text)->toContain('marker-0', 'marker-14');
    }
})->with(['logs', 'all_requests']);

test('dashboard returns six consecutive complete monthly buckets at calendar boundaries', function (string $clock) {
    $this->travelTo(Carbon\Carbon::parse($clock, 'Asia/Tashkent'));
    $admin = makeUserWithRole('admin');
    $project = makeProject('Monthly chart');
    $anchor = now()->startOfMonth();
    $labels = [];
    for ($i = 5; $i >= 0; $i--) {
        $month = $anchor->copy()->subMonths($i);
        $labels[] = $month->copy()->locale('ru')->translatedFormat('M Y');
        $request = ApprovalRequest::create([
            'applicant_id' => $admin->id, 'project_id' => $project->id,
            'name' => 'Month '.$month->format('Y-m'), 'type' => 'approval', 'status' => 'pending_approval',
        ]);
        $request->forceFill(['created_at' => $month->copy()->addDays(9)])->saveQuietly();
    }
    $page = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->viewData('page')['props'];
    expect(collect($page['charts']['months'])->pluck('label')->all())->toBe($labels)
        ->and(collect($page['charts']['months'])->pluck('key')->unique()->count())->toBe(6)
        ->and($page['stats']['totalRequests'])->toBe(6);
})->with(['2026-03-31 12:00:00', '2026-07-31 12:00:00', '2028-02-29 12:00:00', '2027-01-31 12:00:00']);

test('PDF extraction prefers the adjacent explicit total to a later parenthesized component', function (string $total) {
    $parsed = (new PaymentRequestPdfParser)->parseText("Счёт №77\nВсего к оплате: {$total} UZS\nДоставка (20 000,00) и товары 80 000,00 UZS");
    expect($parsed->totalAmount)->toBe(100000.0)->and($parsed->suggestedPaymentAmount)->toBe(100000.0);
})->with(['100 000,00', '100000.00']);

test('generated payment schedule distinguishes pending paid and refused states', function (string $status, string $label) {
    Storage::fake('local');
    $admin = makeUserWithRole('superadmin');
    $project = makeProject('PDF schedule');
    $request = ApprovalRequest::create([
        'applicant_id' => $admin->id, 'project_id' => $project->id, 'name' => 'Schedule',
        'type' => 'approval', 'status' => 'approved', 'currency' => 'USD', 'total_price' => 100,
    ]);
    $request->tranches()->create(['amount' => 100, 'status' => $status, 'comment' => 'STATUS MARKER']);
    $html = view('pdf.request', ['request' => $request->load(['items', 'approvals.approver', 'tranches', 'project', 'applicant']), 'qrData' => '', 'signatures' => []])->render();
    expect($html)->toContain('STATUS MARKER', $label);
    if ($status === 'failed') {
        expect($html)->not->toContain('>Ожидает<');
    }
    $path = app(PdfGeneratorService::class)->generateProtocol($request);
    expect(Storage::disk('local')->get($path))->toStartWith('%PDF-');
})->with([['pending', 'Ожидает'], ['paid', 'Оплачен'], ['failed', 'Отклонён']]);

test('registration doctor treats digit bearing usernames as exact usernames and preserves numeric and phone selectors', function () {
    $wanted = makeUserWithRole('requester', ['username' => 'employee123', 'full_name' => 'Intended Employee', 'telegram_id' => 9876501, 'phone' => '+998901234567']);
    makeUserWithRole('requester', ['username' => 'other', 'full_name' => 'Other Employee', 'telegram_id' => 123, 'phone' => '+998909999999']);
    app()->instance(Nutgram::class, Mockery::mock(Nutgram::class));
    foreach (['@employee123', 'employee123', (string) $wanted->telegram_id, '+998 (90) 123-45-67'] as $selector) {
        expect(Artisan::call('bot:registration-doctor', ['user' => $selector]))->toBe(0);
        expect(Artisan::output())->toContain('Intended Employee')->not->toContain('Other Employee');
    }
});

test('registration doctor refuses a destructive action with an ambiguous explicit name', function () {
    $first = makeUserWithRole('requester', ['full_name' => 'Ambiguous Employee One', 'account_status' => 'new']);
    $second = makeUserWithRole('requester', ['full_name' => 'Ambiguous Employee Two', 'account_status' => 'new']);
    app()->instance(Nutgram::class, Mockery::mock(Nutgram::class));
    expect(Artisan::call('bot:registration-doctor', ['user' => 'Ambiguous Employee', '--purge' => true]))->toBe(1);
    expect(User::find($first->id))->not->toBeNull()->and(User::find($second->id))->not->toBeNull();
});
