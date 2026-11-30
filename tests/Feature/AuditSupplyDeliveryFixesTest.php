<?php

use App\Models\ApprovalRequest;
use App\Services\SupplyWorkflow;
use App\Telegram\Conversations\RecordSupplyDelivery;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->owner = makeUserWithRole('requester');
    $this->director = makeUserWithRole('supplier');
    $this->project = makeProject('Delivery regression project');
    $this->director->projects()->attach($this->project);
    $this->request = ApprovalRequest::create([
        'type' => 'approval', 'status' => 'paid', 'project_id' => $this->project->id,
        'applicant_id' => $this->director->id, 'supply_applicant_id' => $this->owner->id,
        'name' => 'Delivered synthetic procurement', 'currency' => 'UZS', 'total_price' => 100,
        'deadline_from_supplier' => today()->subDay(),
    ]);
    $this->request->tranches()->create(['amount' => 100, 'percent' => 100, 'status' => 'paid']);
});

test('supply filter matches every exposed status and retains the forwarded alias', function (string $filter, string $expected) {
    foreach (['pending_supply', 'pending_approval', 'approval_paused', 'approved', 'rejected', 'cancelled'] as $status) {
        ApprovalRequest::create([
            'type' => $status === 'pending_supply' ? 'supply' : 'approval',
            'status' => $status, 'project_id' => $this->project->id,
            'applicant_id' => $this->director->id, 'supply_applicant_id' => $this->owner->id,
            'name' => 'Filter '.$status,
        ]);
    }
    $this->actingAs($this->director)->get(route('supply.requests', ['status' => $filter]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('requests.total', 1)
        ->where('requests.data.0.status', $expected));
})->with([
    ['pending_supply', 'pending_supply'], ['pending_approval', 'pending_approval'],
    ['forwarded', 'pending_approval'], ['approval_paused', 'approval_paused'],
    ['approved', 'approved'], ['rejected', 'rejected'], ['paid', 'paid'], ['cancelled', 'cancelled'],
]);

test('unknown supply filter is rejected rather than silently broadening the queue', function () {
    $this->actingAs($this->director)->getJson(route('supply.requests', ['status' => 'unknown']))
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->get(route('supply.requests'))->assertOk();
});

test('Telegram receipt requires an explicit current confirmation and preserves paid data', function (bool $expiredCallback) {
    [$bot, $state] = flowBot($this->director);
    if ($expiredCallback) {
        $bot->shouldReceive('answerCallbackQuery')->andThrow(new SergiX44\Nutgram\Telegram\Exceptions\TelegramException('Bad Request: query is too old and response timeout expired or query ID is invalid', 400));
    }
    $dialog = new class extends RecordSupplyDelivery
    {
        use RecordsDialogState;
    };
    $dialog->start($bot, $this->request->id);
    expect($dialog->recordedStep)->toBe('handleDate');
    dialogInput($dialog, $bot, $state, 'handleDate', today()->addDay()->format('d.m.Y'));
    expect($dialog->recordedStep)->toBe('handleDate')->and($this->request->fresh()->factual_delivery_date)->toBeNull();
    dialogInput($dialog, $bot, $state, 'handleDate', today()->format('d.m.Y'));
    expect($dialog->recordedStep)->toBe('handleConfirm');
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:old-dialog');
    expect($this->request->fresh()->factual_delivery_date)->toBeNull();
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:'.$dialog->confirmationToken);
    expect($dialog->ended)->toBeTrue()
        ->and($this->request->fresh()->factual_delivery_date->toDateString())->toBe(today()->toDateString())
        ->and($this->request->fresh()->revision)->toBe(1)
        ->and($this->request->fresh()->status)->toBe('paid')
        ->and($this->request->tranches()->sole()->status)->toBe('paid')
        ->and(ApprovalRequest::overdueSupply()->whereKey($this->request->id)->exists())->toBeFalse();
    $receipt = json_decode(DB::table('request_effects')->where('event', 'delivered')->value('payload'), true);
    expect($receipt['recorded_by'])->toBe($this->director->id)
        ->and($receipt['factual_delivery_date'])->toBe(today()->toDateString());
    // The same saved dialog can be replayed after transport uncertainty without a second receipt.
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:'.$dialog->confirmationToken);
    expect(DB::table('request_effects')->where('event', 'delivered')->count())->toBe(1);
})->with([false, true]);

test('Telegram receipt rechecks the current project and route generation at confirmation', function (string $change) {
    [$bot, $state] = flowBot($this->director);
    $dialog = new class extends RecordSupplyDelivery
    {
        use RecordsDialogState;
    };
    $dialog->start($bot, $this->request->id);
    dialogInput($dialog, $bot, $state, 'handleDate', today()->format('d.m.Y'));
    if ($change === 'project') {
        $this->director->projects()->detach();
    } else {
        $this->request->increment('revision');
    }
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:'.$dialog->confirmationToken);
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->factual_delivery_date)->toBeNull()
        ->and(DB::table('request_effects')->where('event', 'delivered')->count())->toBe(0);
})->with(['project', 'revision']);

test('receipt refuses attempts to rewrite an existing factual date', function () {
    $workflow = app(SupplyWorkflow::class);
    $workflow->recordDelivery($this->request->id, $this->director, ['revision' => 1, 'factual_delivery_date' => today()->toDateString()]);
    expect(fn () => $workflow->recordDelivery($this->request->id, $this->director, [
        'revision' => 1, 'factual_delivery_date' => today()->subDay()->toDateString(),
    ]))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($this->request->fresh()->factual_delivery_date->toDateString())->toBe(today()->toDateString())
        ->and(DB::table('request_effects')->where('event', 'delivered')->count())->toBe(1);
});

test('recording delivery refreshes the available protocol and leaves earlier copies in storage', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    $disk->put('protocols/earlier.pdf', '%PDF earlier');
    $this->request->update(['pdf_url' => 'protocols/earlier.pdf']);
    fakeBot();
    $generator = $this->mock(\App\Services\PdfGeneratorService::class);
    $generator->shouldReceive('generateProtocol')->once()->andReturnUsing(function (ApprovalRequest $request) use ($disk) {
        expect($request->factual_delivery_date->toDateString())->toBe(today()->toDateString());
        expect($request->status)->toBe('paid');
        $disk->put('protocols/delivered.pdf', '%PDF delivered');
        $request->update(['pdf_url' => 'protocols/delivered.pdf']);

        return 'protocols/delivered.pdf';
    });
    app(SupplyWorkflow::class)->recordDelivery($this->request->id, $this->director, [
        'revision' => $this->request->revision, 'factual_delivery_date' => today()->toDateString(),
    ]);
    $event = DB::table('request_effects')->where('event', 'delivered')->sole();
    app(\App\Services\RequestEffects::class)->deliver($event->id);
    app(\App\Services\RequestEffects::class)->deliver($event->id);

    expect($this->request->fresh()->pdf_url)->toBe('protocols/delivered.pdf');
    $disk->assertExists(['protocols/earlier.pdf', 'protocols/delivered.pdf']);
});
