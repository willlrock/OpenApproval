<?php

use App\Models\ApprovalRequest;
use App\Services\RequestDeliveryStatus;
use App\Services\RequestEffects;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->actor = makeUserWithRole('admin');
    $this->request = ApprovalRequest::create(['project_id' => makeProject()->id, 'applicant_id' => $this->actor->id,
        'name' => str_repeat('Длинное название ', 10), 'type' => 'approval', 'status' => 'approved']);
    app(RequestEffects::class)->record($this->request, 'paid');
    $this->effectId = DB::table('request_effects')->value('id');
});

test('removed delivery page is unavailable', function (string $role) {
    $this->actingAs(makeUserWithRole($role))->get('/dashboard/deliveries')->assertNotFound();
})->with(['admin', 'superadmin', 'accountant', 'supplier', 'requester']);

test('overview combines pending sources and hides completed records', function () {
    DB::table('request_creation_notifications')->insert(['approval_request_id' => $this->request->id, 'revision' => 1, 'created_at' => now()->subHours(3), 'completed_steps' => '[]']);
    DB::table('request_effects')->where('id', $this->effectId)->update(['completed_steps' => json_encode(['pdf', 'sheets'])]);
    $overview = app(RequestDeliveryStatus::class)->overview();
    $rows = $overview['deliveries']->items();
    expect($overview['summary'])->toBe(['effects' => 1, 'notifications' => 1])
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]['event'])->toBe('Первое уведомление согласующему')
        ->and($rows[1]['completed_steps'])->toBe(2);
    DB::table('request_effects')->where('id', $this->effectId)->update(['completed_at' => now()]);
    DB::table('request_creation_notifications')->update(['delivered_at' => now()]);
    expect(app(RequestDeliveryStatus::class)->overview()['deliveries']->total())->toBe(0);
});

test('diagnostics redact transport payloads and clear only the recovered step', function () {
    $status = app(RequestDeliveryStatus::class);
    $error = new GuzzleHttp\Exception\ConnectException('secret botTOKEN password email@example.com', new GuzzleHttp\Psr7\Request('GET', 'https://api.telegram.org/botTOKEN/test'));
    $status->failed('effect', $this->effectId, 1, 'pdf:123', $error);
    $status->failed('effect', $this->effectId, 1, 'sheets', new RuntimeException('password'));
    $rows = $status->overview()['deliveries']->items();
    expect($rows[0]['failures'])->toHaveCount(2)->and(json_encode($rows))->not->toContain('TOKEN', 'password', 'email@example.com');
    $status->succeeded('effect', $this->effectId, 1, 'pdf:123');
    expect($status->overview()['deliveries']->items()[0]['failures'])->toHaveCount(1);
    $status->succeeded('effect', $this->effectId, 1, 'sheets');
    expect($status->overview()['deliveries']->items()[0]['failures'])->toBe([]);
});

test('old revisions cannot inherit diagnostics from another generation', function () {
    app(RequestDeliveryStatus::class)->failed('effect', $this->effectId, 1, 'sheets', new RuntimeException('failure'));
    DB::table('request_effects')->where('id', $this->effectId)->update(['revision' => 2]);
    $row = app(RequestDeliveryStatus::class)->overview()['deliveries']->items()[0];
    expect($row['failures'])->toBe([])->and($row['state'])->toContain('Устаревшая');
});

test('diagnostics failure never turns a successful delivery into a retry', function () {
    Cache::shouldReceive('get')->twice()->andThrow(new RuntimeException('cache unavailable'));
    $status = app(RequestDeliveryStatus::class);
    $status->failed('effect', $this->effectId, 1, 'pdf', new RuntimeException('delivery unavailable'));
    $status->succeeded('effect', $this->effectId, 1, 'pdf');
});

test('delivery overview remains readable when diagnostic cache is unavailable', function () {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache unavailable'));
    $rows = app(RequestDeliveryStatus::class)->overview()['deliveries']->items();
    expect($rows)->toHaveCount(1)->and($rows[0]['failures'])->toBe([]);
});

test('creation notification explains an unavailable Telegram recipient at the scheduled level', function (int $level) {
    $this->request->update(['status' => 'pending_approval', 'expected_approval_level' => $level]);
    $approver = makeUserWithRole('approver', ['telegram_id' => null]);
    $this->request->approvals()->create(['approver_id' => $approver->id, 'level' => $level, 'status' => 'pending']);
    app(App\Services\RequestCreationNotifier::class)->schedule($this->request);
    $rows = collect(app(RequestDeliveryStatus::class)->overview()['deliveries']->items());
    expect($rows->firstWhere('key', 'creation:'.$this->request->id)['state'])->toBe('У согласующего не привязан Telegram.');
})->with([1, 2]);

test('delivery list is bounded and provides the next page', function () {
    for ($i = 0; $i < 30; $i++) {
        app(RequestEffects::class)->record($this->request, 'tranche:'.$i);
    }
    $result = app(RequestDeliveryStatus::class)->overview()['deliveries'];
    expect($result->total())->toBe(31)->and($result->items())->toHaveCount(25)->and($result->lastPage())->toBe(2);
});
