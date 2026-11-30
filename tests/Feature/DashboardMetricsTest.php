<?php

use App\Jobs\Deadline\NotifyOverdueRequestsJob;
use App\Jobs\Deadline\NotifyStuckApprovalsJob;
use App\Jobs\Deadline\NotifySupplyDeadlinesJob;
use App\Models\ApprovalRequest;
use App\Models\RequestApproval;
use App\Services\DashboardMetrics;
use App\Services\DeadlineNotifier;
use App\Services\TrancheWorkflow;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->bot = fakeBot();
    $this->travelTo(now()->setDate(2026, 9, 8)->setTime(12, 0));
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject('Metrics');
});

function metricRequest(array $attributes = []): ApprovalRequest
{
    return ApprovalRequest::create(array_merge([
        'applicant_id' => test()->owner->id, 'project_id' => test()->project->id,
        'type' => 'approval', 'name' => 'Metrics request', 'status' => 'approved',
        'currency' => 'UZS', 'transaction_type' => 'bank', 'total_price' => 100,
        'expected_approval_level' => 1,
    ], $attributes));
}

test('dashboard keeps overdue work outside the report period and separates paid from approved counts', function () {
    $admin = makeUserWithRole('admin');
    metricRequest(['deadline_date' => '2026-09-01'])->forceFill(['created_at' => '2026-08-20'])->save();
    metricRequest()->forceFill(['created_at' => '2026-09-05'])->save();
    metricRequest(['status' => 'paid'])->forceFill(['created_at' => '2026-09-06'])->save();

    $this->actingAs($admin)->get('/dashboard?date_from=2026-09-01&date_to=2026-09-08')
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('stats.totalRequests', 2)->where('stats.approvedRequests', 1)
        ->where('stats.paidRequests', 1)->where('projectStats.0.approved_count', 1)
        ->where('projectStats.0.paid_count', 1)->where('charts.months', [['key' => '2026-09', 'label' => 'сен 2026']])
        ->where('charts.moneyByMonth.UZS.approved', [200])->where('attention.overduePayment', 1));
});

test('dashboard separates refused payments from overdue payments in counts, drill-downs and totals', function () {
    $admin = makeUserWithRole('admin');
    $overdue = today()->subDay();
    $refused = metricRequest(['deadline_date' => $overdue]);
    $refused->tranches()->create(['amount' => 100, 'status' => 'pending']);
    app(TrancheWorkflow::class)->rejectUnpaid($admin, $refused->id, 'Уточнить реквизиты');
    $mixed = metricRequest(['deadline_date' => $overdue]);
    $mixed->tranches()->create(['amount' => 30, 'status' => 'paid']);
    $mixed->tranches()->create(['amount' => 50, 'status' => 'pending']);
    $mixed->tranches()->create(['amount' => 20, 'status' => 'failed']);
    $cancelled = metricRequest(['status' => 'cancelled', 'deadline_date' => $overdue]);
    $cancelled->tranches()->create(['amount' => 100, 'status' => 'failed']);
    metricRequest(['project_id' => makeProject('Another project')->id, 'deadline_date' => $overdue]);

    $filters = ['project_id' => $this->project->id];
    $this->actingAs($admin)->get(route('dashboard', $filters))->assertInertia(fn ($page) => $page
        ->where('attention.overduePayment', 1)->where('attention.paymentRejected', 2)
        ->where('counts.cancelled', 1)->where('financialSummary.UZS.remaining', 170)
        ->where('financialSummary.UZS.overdue', 50)->where('financialSummary.UZS.rejected', 120));
    $this->get(route('requests', $filters + ['attention' => 'overdue-payment']))->assertInertia(fn ($page) => $page
        ->has('requests.data', 1)->where('requests.data.0.id', $mixed->id));
    $this->get(route('requests', $filters + ['attention' => 'payment-rejected', 'sort' => 'id', 'direction' => 'asc']))->assertInertia(fn ($page) => $page
        ->has('requests.data', 2)->where('requests.data.0.id', $refused->id)->where('requests.data.1.id', $mixed->id));
    $this->get(route('dashboard', $filters + ['date_to' => '2026-09-01']))->assertInertia(fn ($page) => $page
        ->where('stats.totalRequests', 0)->where('attention.overduePayment', 1)->where('attention.paymentRejected', 2));
});

test('monthly chart follows the end of a historical report period', function () {
    $june = metricRequest(['status' => 'paid']);
    $june->forceFill(['created_at' => '2025-06-15'])->save();
    $june->tranches()->create(['amount' => 60, 'status' => 'paid', 'paid_at' => '2025-06-18 10:00:00']);
    $june->tranches()->create(['amount' => 40, 'status' => 'paid', 'paid_at' => '2025-06-28 10:00:00']);
    metricRequest(['status' => 'paid'])->forceFill(['created_at' => '2025-06-25'])->save();
    $this->actingAs(makeUserWithRole('admin'))->get(route('dashboard', ['date_from' => '2025-05-01', 'date_to' => '2025-06-20']))
        ->assertInertia(fn ($page) => $page->where('charts.months.0.key', '2025-05')->where('charts.months.1.key', '2025-06')
            ->has('charts.months', 2)
            ->where('charts.moneyByMonth.UZS', ['approved' => [0, 100], 'paid' => [0, 60]]));
});

test('a period starting after this month shows that month instead of failing', function () {
    $this->actingAs(makeUserWithRole('admin'))->get(route('dashboard', ['date_from' => '2026-12-15']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('charts.months', [['key' => '2026-12', 'label' => 'дек 2026']])
            ->where('charts.decisionDays', [['median' => null, 'count' => 0]]));
});

test('charts keep to the exact days of the period inside its month', function () {
    $approver = makeUserWithRole('approver');
    $inside = metricRequest();
    $inside->forceFill(['created_at' => '2026-09-06 10:00:00'])->save();
    $inside->tranches()->create(['amount' => 20, 'status' => 'paid', 'paid_at' => '2026-09-07 10:00:00']);
    $inside->tranches()->create(['amount' => 40, 'status' => 'paid', 'paid_at' => '2026-09-02 10:00:00']);
    metricRequest(['total_price' => 250])->forceFill(['created_at' => '2026-09-02 10:00:00'])->save();
    $decide = function (string $started, string $decided) use ($approver) {
        $approval = metricRequest(['status' => 'pending_approval'])->approvals()
            ->create(['approver_id' => $approver->id, 'level' => 1, 'status' => 'approved', 'action_date' => $decided]);
        $approval->forceFill(['created_at' => $started])->saveQuietly();
    };
    $decide('2026-09-05 12:00', '2026-09-06 12:00');
    $decide('2026-09-01 12:00', '2026-09-04 12:00');

    $charts = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'), ['date_from' => '2026-09-05', 'date_to' => '2026-09-08']);

    expect($charts['moneyByMonth']['UZS'])->toBe(['approved' => [100], 'paid' => [20]])
        ->and($charts['decisionDays'])->toBe([['median' => 1.0, 'count' => 1]]);
});

test('the decision tile counts the whole queue that «На согласование» opens', function () {
    $approver = makeUserWithRole('approver');
    $other = makeProject('Other queue');
    $approver->projects()->attach([$this->project->id, $other->id]);
    foreach ([$this->project, $other] as $project) {
        metricRequest(['status' => 'pending_approval', 'project_id' => $project->id])->approvals()
            ->create(['approver_id' => $approver->id, 'level' => 1, 'status' => 'pending']);
    }
    $this->actingAs($approver)->get(route('dashboard', ['project_id' => $this->project->id]))
        ->assertInertia(fn ($page) => $page->where('myQueueCount', 2)->where('navigationCounts.approvals', 2));
});

test('refused tranches wait for a decision apart from the payment schedule', function () {
    $request = metricRequest(['deadline_date' => today()->addDays(3)]);
    $request->tranches()->create(['amount' => 30, 'status' => 'pending', 'due_date' => today()->subDay()]);
    $request->tranches()->create(['amount' => 20, 'status' => 'failed', 'due_date' => today()->subDay()]);
    $request->tranches()->create(['amount' => 50, 'status' => 'pending']);

    $due = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'))['paymentsDue']['UZS'];

    expect($due)->toEqual(['overdue' => 30, 'rejected' => 20, 'week1' => 50, 'week2' => 0, 'week3' => 0, 'week4' => 0, 'later' => 0, 'undated' => 0]);
});

test('dashboard aggregates integer cents and calculates remaining balances per request', function () {
    $overpaid = metricRequest(['total_price' => '0.01']);
    $overpaid->tranches()->create(['amount' => '0.03', 'status' => 'paid', 'paid_at' => now()]);
    $unpaid = metricRequest(['total_price' => '0.12', 'deadline_date' => today()->subDay()]);
    $unpaid->tranches()->create(['amount' => '0.12', 'status' => 'pending']);

    $metrics = app(DashboardMetrics::class)->forUser(makeUserWithRole('admin'));

    expect($metrics['financialSummary']['UZS'])->toBe([
        'approved' => 0.13, 'paid' => 0.03, 'remaining' => 0.12, 'overdue' => 0.12, 'rejected' => 0,
    ])->and($metrics['paymentActivity']['UZS'])->toBe(0.03)
        ->and($metrics['paymentDataIssues'])->toBe(1);
});

test('dashboard counts partial payments and paid requests separately without mixing currencies or documents', function () {
    $admin = makeUserWithRole('admin');
    $partial = metricRequest(['deadline_date' => today()->subDay()]);
    $partial->tranches()->create(['amount' => 40, 'status' => 'paid']);
    $partial->tranches()->create(['amount' => 20, 'status' => 'pending', 'due_date' => today()->subDay()]);
    $partial->tranches()->create(['amount' => 40, 'status' => 'pending', 'due_date' => today()->addDay()]);
    $paid = metricRequest(['status' => 'paid', 'total_price' => 50]);
    $paid->tranches()->create(['amount' => 50, 'status' => 'paid']);
    metricRequest(['currency' => 'USD', 'total_price' => '10.25']);
    metricRequest(['type' => 'management_document', 'total_price' => 9999]);
    metricRequest(['status' => 'rejected', 'total_price' => 8888]);
    metricRequest(['total_price' => 7777])->delete();
    $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('stats.paidRequests', 1)
        ->where('financialSummary.UZS.approved', 150)
        ->where('financialSummary.UZS.paid', 90)
        ->where('financialSummary.UZS.remaining', 60)
        ->where('financialSummary.UZS.overdue', 20)
        ->where('financialSummary.USD.approved', 10.25)
        ->where('attention.overduePayment', 1)
        ->where('paymentDataIssues', 0));
    $this->get(route('requests', ['attention' => 'overdue-payment']))->assertInertia(fn ($page) => $page
        ->has('requests.data', 1)->where('requests.data.0.id', $partial->id));
});

test('supply directors see metrics across request types', function () {
    $supplier = makeUserWithRole('supplier');
    $supplier->projects()->attach($this->project);
    metricRequest(['deadline_date' => today()->subDay()]);
    metricRequest(['type' => 'management_document', 'deadline_date' => today()->subDay()]);
    $supply = metricRequest(['type' => 'supply', 'deadline_date' => today()->subDay()]);
    $this->actingAs($supplier)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('financialSummary.UZS.approved', 200)->where('attention.overduePayment', 2));
    $this->get(route('requests', ['attention' => 'overdue-payment']))->assertInertia(fn ($page) => $page
        ->has('requests.data', 2));
});

test('today is not overdue and undated tranches inherit the request deadline', function () {
    $today = metricRequest(['deadline_date' => today()]);
    $late = metricRequest(['deadline_date' => today()->subDay(), 'payment_commitment_date' => today()->addDay()]);
    $late->tranches()->create(['amount' => 100, 'status' => 'pending']);
    expect(ApprovalRequest::overduePayment()->pluck('id')->all())->toBe([$late->id]);
    $metrics = app(DashboardMetrics::class)->forUser(makeUserWithRole('admin'));
    expect($metrics['financialSummary']['UZS']['overdue'])->toEqual(100);
});

test('paid but undelivered requests remain in upcoming and overdue delivery control', function () {
    $late = metricRequest(['status' => 'paid', 'deadline_from_supplier' => today()->subDay()]);
    $soon = metricRequest(['status' => 'paid', 'deadline_from_supplier' => today()->addDay()]);
    metricRequest(['status' => 'paid', 'deadline_from_supplier' => today()->subDay(), 'factual_delivery_date' => today()]);
    $notifier = app(DeadlineNotifier::class);
    (new NotifySupplyDeadlinesJob)->handle($notifier);
    expect($this->bot->messagesTo($this->owner->telegram_id))->toHaveCount(1);
    (new NotifyOverdueRequestsJob)->handle($notifier);
    expect($this->bot->messagesTo($this->owner->telegram_id))->toHaveCount(2);
    expect(ApprovalRequest::overdueSupply()->pluck('id')->all())->toBe([$late->id]);
    $this->actingAs(makeUserWithRole('admin'))->get(route('requests', ['attention' => 'overdue-supply']))
        ->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.id', $late->id));
});

test('second approver time starts when the previous approver finishes and dashboard ignores reminder cooldown', function () {
    $first = makeUserWithRole('approver');
    $second = makeUserWithRole('approver');
    $request = metricRequest(['status' => 'pending_approval', 'expected_approval_level' => 2]);
    $second->projects()->attach($request->project_id);
    $request->approvals()->create(['approver_id' => $first->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()->subHour()]);
    $approval = $request->approvals()->create(['approver_id' => $second->id, 'level' => 2, 'status' => 'pending']);
    $approval->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();
    expect(RequestApproval::stuck()->count())->toBe(0);
    (new NotifyStuckApprovalsJob)->handle(app(DeadlineNotifier::class));
    expect($this->bot->messages)->toBeEmpty();
    $this->travel(25)->hours();
    (new NotifyStuckApprovalsJob)->handle(app(DeadlineNotifier::class));
    expect($this->bot->messagesTo($second->telegram_id))->toHaveCount(1);
    $metrics = app(DashboardMetrics::class)->forUser(makeUserWithRole('admin'));
    expect($metrics['attention']['stuckApproval'])->toBe(1);
    (new NotifyStuckApprovalsJob)->handle(app(DeadlineNotifier::class));
    expect($this->bot->messagesTo($second->telegram_id))->toHaveCount(1);
});

test('payment writes a dedicated date while historic paid rows remain undated', function () {
    $admin = makeUserWithRole('admin');
    $request = metricRequest();
    $old = $request->tranches()->create(['amount' => 40, 'status' => 'paid']);
    $new = $request->tranches()->create(['amount' => 60, 'status' => 'pending']);
    app(TrancheWorkflow::class)->update($admin, $request->id, $new->id, ['status' => 'paid']);
    expect($new->fresh()->paid_at->equalTo(now()))->toBeTrue()
        ->and($old->fresh()->paid_at)->toBeNull()->and($request->fresh()->status)->toBe('paid');
});

test('overdue schedule generates one notice per tranche only for assigned finance users', function () {
    $related = makeUserWithRole('accountant');
    $related->projects()->attach($this->project);
    $unrelated = makeUserWithRole('accountant');
    $request = metricRequest(['deadline_date' => today()->subDay()]);
    $request->tranches()->create(['amount' => 100, 'status' => 'pending', 'due_date' => today()->subDay()]);
    (new NotifyOverdueRequestsJob)->handle(app(DeadlineNotifier::class));
    expect($this->bot->messagesTo($related->telegram_id))->toHaveCount(1)
        ->and($this->bot->messagesTo($unrelated->telegram_id))->toBeEmpty();
});

test('inconsistent legacy paid records are flagged rather than inventing tranche payments', function () {
    metricRequest(['status' => 'paid']);
    $metrics = app(DashboardMetrics::class)->forUser(makeUserWithRole('admin'));
    expect($metrics['paymentDataIssues'])->toBe(1)
        ->and($metrics['financialSummary']['UZS']['paid'])->toEqual(0)
        ->and($metrics['financialSummary']['UZS']['remaining'])->toEqual(0);
});

test('dashboard filters scope every metric and allow an end date without a start date', function () {
    $admin = makeUserWithRole('admin');
    $r = metricRequest();
    $r->forceFill(['created_at' => '2026-09-01 12:00:00'])->save();
    metricRequest()->forceFill(['created_at' => '2026-08-01 12:00:00'])->save();
    metricRequest(['project_id' => makeProject('Other')->id]);
    $this->actingAs($admin)->get('/dashboard?project_id='.$this->project->id.'&date_from=2026-09-01&date_to=2026-09-08')->assertOk()->assertInertia(fn ($p) => $p->where('stats.totalRequests', 1)->where('financialSummary.UZS.approved', 100)->where('projectStats.0.total_count', 1)->where('charts.moneyByMonth.UZS.approved', [100]));
    $this->get('/dashboard?date_to=2026-09-08')->assertOk();
    $this->getJson('/dashboard?date_from=2026-09-08&date_to=2026-01-01')->assertUnprocessable();
});

test('payment activity uses paid date independently of request creation and reports unknown dates', function () {
    $r = metricRequest();
    $r->forceFill(['created_at' => '2026-01-01'])->save();
    $r->tranches()->create(['amount' => 30, 'status' => 'paid', 'paid_at' => '2026-09-02 10:00:00']);
    $r->tranches()->create(['amount' => 20, 'status' => 'paid', 'paid_at' => '2026-08-02 10:00:00']);
    $r->tranches()->create(['amount' => 10, 'status' => 'paid']);
    $data = app(DashboardMetrics::class)->forUser(makeUserWithRole('admin'), ['date_from' => '2026-09-01', 'date_to' => '2026-09-08']);
    expect($data['financialSummary'])->toBe([])->and((float) $data['paymentActivity']['UZS'])->toBe(30.0)->and($data['undatedPayments'])->toBe(1);
});

test('empty dashboard dates are omitted from drill down filters', function () {
    $this->actingAs(makeUserWithRole('admin'))->get('/dashboard?project_id='.$this->project->id.'&date_from=&date_to=')->assertOk()->assertInertia(fn ($p) => $p->where('filters', ['project_id' => (string) $this->project->id]));
});

test('chart months follow the period filter and are capped at twelve', function (array $filters, string $first, string $last, int $count) {
    $months = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'), $filters)['months'];
    expect($months[0]['key'])->toBe($first)->and(end($months)['key'])->toBe($last)->and($months)->toHaveCount($count);
})->with([
    'default' => [[], '2026-04', '2026-09', 6],
    'start only' => [['date_from' => '2026-07-15'], '2026-07', '2026-09', 3],
    'end only' => [['date_to' => '2026-03-31'], '2025-10', '2026-03', 6],
    'long period' => [['date_from' => '2024-01-01', 'date_to' => '2026-09-08'], '2025-10', '2026-09', 12],
]);

test('money by month separates approved and paid amounts per currency without documents', function () {
    $approved = metricRequest(['total_price' => '100.50']);
    $approved->forceFill(['created_at' => '2026-08-10'])->save();
    $approved->tranches()->create(['amount' => 40, 'status' => 'paid', 'paid_at' => '2026-09-02 10:00:00']);
    $approved->tranches()->create(['amount' => 10, 'status' => 'paid', 'paid_at' => '2025-01-02 10:00:00']);
    $approved->tranches()->create(['amount' => 50, 'status' => 'pending']);
    metricRequest(['status' => 'paid', 'total_price' => 20]);
    metricRequest(['currency' => null, 'total_price' => 5]);
    metricRequest(['type' => 'management_document', 'total_price' => 9999]);
    metricRequest(['status' => 'pending_approval', 'total_price' => 7777]);
    metricRequest(['project_id' => makeProject('Other')->id, 'total_price' => 3]);

    $charts = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'), ['project_id' => $this->project->id]);

    expect($charts['moneyByMonth'])->toBe([
        'UZS' => ['approved' => [0, 0, 0, 0, 100.5, 20], 'paid' => [0, 0, 0, 0, 0, 40]],
        'Без валюты' => ['approved' => [0, 0, 0, 0, 0, 5], 'paid' => [0, 0, 0, 0, 0, 0]],
    ]);
});

test('decision days take the median wait of each stage by month of the decision', function () {
    $approver = makeUserWithRole('approver');
    $decide = function (string $started, string $decided, string $status = 'approved') use ($approver) {
        $request = metricRequest(['status' => 'pending_approval']);
        $approval = $request->approvals()->create(['approver_id' => $approver->id, 'level' => 1, 'status' => $status, 'action_date' => $decided]);
        $approval->forceFill(['created_at' => $started])->saveQuietly();

        return $request;
    };
    $decide('2026-09-01 12:00', '2026-09-02 12:00');
    $decide('2026-09-01 12:00', '2026-09-04 12:00', 'rejected');
    // A return for revision is a rejected decision with a «На доработку» comment.
    $decide('2026-09-01 12:00', '2026-09-07 12:00', 'rejected');
    $decide('2026-08-01 12:00', '2026-08-02 00:00');
    $decide('2026-08-01 12:00', '2026-08-03 12:00');
    $second = $decide('2026-07-01 12:00', '2026-07-02 12:00');
    // The second level waits from the first level's decision, not from the route's creation.
    $later = $second->approvals()->create(['approver_id' => makeUserWithRole('approver')->id, 'level' => 2, 'status' => 'approved', 'action_date' => '2026-07-04 12:00']);
    $later->forceFill(['created_at' => '2026-07-01 12:00'])->saveQuietly();
    $second->approvals()->create(['approver_id' => makeUserWithRole('approver')->id, 'level' => 3, 'status' => 'pending']);

    $days = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'))['decisionDays'];

    expect($days)->toBe([
        ['median' => null, 'count' => 0], ['median' => null, 'count' => 0], ['median' => null, 'count' => 0],
        ['median' => 1.5, 'count' => 2], ['median' => 1.25, 'count' => 2], ['median' => 3.0, 'count' => 3],
    ]);
});

test('a same-day decision keeps a non-zero median', function () {
    $request = metricRequest(['status' => 'pending_approval']);
    $approval = $request->approvals()->create(['approver_id' => makeUserWithRole('approver')->id, 'level' => 1, 'status' => 'approved', 'action_date' => '2026-09-01 14:00']);
    $approval->forceFill(['created_at' => '2026-09-01 12:00'])->saveQuietly();

    $days = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'))['decisionDays'];

    expect(end($days))->toBe(['median' => 0.08, 'count' => 1]);
});

test('payments due group what remains to pay by how soon it is due', function () {
    $scheduled = metricRequest(['deadline_date' => today()->addDays(40)]);
    // Both edges of every window as labelled: 0–7, 8–14, 15–21, 22–30, then 31+.
    foreach ([-3 => 1, 0 => 2, 7 => 4, 8 => 8, 14 => 16, 15 => 32, 21 => 64, 22 => 128, 30 => 256, 31 => 1024] as $days => $amount) {
        $scheduled->tranches()->create(['amount' => $amount, 'status' => 'pending', 'due_date' => today()->addDays($days)]);
    }
    $scheduled->tranches()->create(['amount' => 512, 'status' => 'failed']);
    $scheduled->tranches()->create(['amount' => 9999, 'status' => 'paid', 'due_date' => today()->subDay()]);
    metricRequest(['total_price' => 1000, 'deadline_date' => today()->subDay()]);
    metricRequest(['total_price' => 2000]);
    metricRequest(['currency' => '', 'total_price' => 7]);
    metricRequest(['status' => 'paid', 'total_price' => 8888]);

    $due = app(DashboardMetrics::class)->charts(makeUserWithRole('admin'))['paymentsDue'];

    expect($due)->toEqual([
        'UZS' => ['overdue' => 1001, 'rejected' => 512, 'week1' => 6, 'week2' => 24, 'week3' => 96, 'week4' => 384, 'later' => 1024, 'undated' => 2000],
        'Без валюты' => ['overdue' => 0, 'rejected' => 0, 'week1' => 0, 'week2' => 0, 'week3' => 0, 'week4' => 0, 'later' => 0, 'undated' => 7],
    ]);
});

test('missing currency has the same readable key in obligations, projects and actual payments', function () {
    $request = metricRequest(['currency' => null, 'status' => 'paid', 'total_price' => 100]);
    $request->tranches()->create(['amount' => 100, 'percent' => 100, 'status' => 'paid', 'paid_at' => now()]);
    metricRequest(['currency' => '0', 'total_price' => 25]);
    $admin = makeUserWithRole('admin');
    $metrics = app(DashboardMetrics::class)->forUser($admin);
    expect(array_keys($metrics['financialSummary']))->toBe(['Без валюты'])
        ->and(array_keys($metrics['paymentActivity']))->toBe(['Без валюты']);
    $this->actingAs($admin)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('projectStats.0.approved_sums', ['Без валюты' => 125])
        ->where('financialSummary.Без валюты.approved', 125));
});
