<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$app = require __DIR__.'/bootstrap.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== $runtime.'/database.sqlite') {
    throw new RuntimeException('Refusing to change a non-browser database.');
}
$command = $argv[1] ?? '';
if ($command === 'seed') {
    if (filesize($runtime.'/database.sqlite') !== 0) {
        throw new RuntimeException('Refusing to reseed an existing database.');
    }
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    foreach (['superadmin', 'admin', 'requester', 'approver', 'supplier', 'accountant', 'treasurer'] as $role) {
        App\Models\Role::firstOrCreate(['name' => $role]);
    }
    $project = App\Models\Project::create(['name' => 'Browser project', 'is_active' => true]);
    $users = [];
    foreach (['requester', 'approver', 'accountant', 'admin'] as $index => $role) {
        $user = App\Models\User::factory()->role($role)->create([
            'full_name' => 'Browser '.$role, 'phone' => '99890000000'.($index + 1),
            'password' => Illuminate\Support\Facades\Hash::make('Browser-only-468!'),
            'lang' => 'ru', 'is_active' => true, 'account_status' => 'approved',
        ]);
        $user->projects()->attach($project);
        $users[$role] = $user->id;
    }
    $supplier = App\Models\Supplier::create(['name' => 'Browser supplier', 'inn' => '001234567', 'is_active' => true]);
    $request = App\Models\ApprovalRequest::create([
        'type' => 'approval', 'project_id' => $project->id, 'applicant_id' => $users['requester'],
        'name' => 'Browser stale payment', 'currency' => 'UZS', 'total_price' => 100,
        'transaction_type' => 'bank', 'status' => 'approved', 'expected_approval_level' => 1,
        'supplier_id' => $supplier->id, 'supplier_name' => $supplier->name,
    ]);
    $request->tranches()->create(['amount' => 100, 'percent' => 100, 'status' => 'pending', 'due_date' => today()]);
    $cash = App\Models\ApprovalRequest::create(array_replace($request->getAttributes(), [
        'id' => null, 'name' => str_repeat('Подготовка наличных к выдаче по заявке на оборудование. ', 4),
        'transaction_type' => 'cash',
    ]));
    foreach ([60, 40] as $amount) {
        $cash->tranches()->create(['amount' => $amount, 'status' => 'pending', 'due_date' => today()]);
    }
    $pending = App\Models\ApprovalRequest::create(array_replace($request->getAttributes(), ['id' => null, 'name' => 'Browser revoked request', 'status' => 'pending_approval']));
    $pending->approvals()->create(['approver_id' => $users['approver'], 'level' => 1, 'status' => 'pending']);
    // Each journey has its own accounts and membership. The revocation case
    // above cannot change another test's route, regardless of file order.
    $journeys = [];
    foreach (['desktop', 'mobile'] as $offset => $scenario) {
        $journeyProject = App\Models\Project::create(['name' => 'Browser '.$scenario, 'is_active' => true]);
        $journeyUsers = [];
        foreach (['requester', 'approver', 'accountant', 'admin'] as $index => $role) {
            $phone = '998900000'.str_pad((string) (10 + $offset * 10 + $index), 3, '0', STR_PAD_LEFT);
            $user = App\Models\User::factory()->role($role)->create([
                'full_name' => 'Browser '.$scenario.' '.$role, 'phone' => $phone,
                'password' => Illuminate\Support\Facades\Hash::make('Browser-only-468!'),
                'lang' => 'ru', 'is_active' => true, 'account_status' => 'approved',
            ]);
            $user->projects()->attach($journeyProject);
            $journeyUsers[$role] = ['id' => $user->id, 'phone' => $phone];
        }
        $journeys[$scenario] = ['project' => $journeyProject->id, 'users' => $journeyUsers];
    }
    file_put_contents($runtime.'/ids.json', json_encode(['users' => $users, 'project' => $project->id, 'supplier' => $supplier->id, 'stale' => $request->id, 'cash' => $cash->id, 'pending' => $pending->id, 'journeys' => $journeys], JSON_THROW_ON_ERROR));
    echo "Synthetic browser database prepared.\n";
} elseif ($command === 'ids') {
    echo file_get_contents($runtime.'/ids.json');
} elseif ($command === 'snapshot') {
    $request = App\Models\ApprovalRequest::with(['items', 'approvals', 'tranches'])->findOrFail((int) ($argv[2] ?? 0));
    echo json_encode($request->toArray(), JSON_THROW_ON_ERROR);
} elseif ($command === 'counts') {
    echo json_encode(['requests' => App\Models\ApprovalRequest::count(), 'suppliers' => App\Models\Supplier::count()], JSON_THROW_ON_ERROR);
} elseif ($command === 'history') {
    echo json_encode(Illuminate\Support\Facades\DB::table('request_revisions')->where('approval_request_id', (int) ($argv[2] ?? 0))->get(), JSON_THROW_ON_ERROR);
} elseif ($command === 'revoke') {
    $ids = json_decode(file_get_contents($runtime.'/ids.json'), true, flags: JSON_THROW_ON_ERROR);
    app(App\Services\UserAdministration::class)->toggleProject(App\Models\User::findOrFail($ids['users']['admin']), $ids['users']['approver'], $ids['project']);
    echo "Project membership revoked through UserAdministration.\n";
} else {
    throw new RuntimeException('Unknown browser fixture command.');
}
