<?php

use App\Models\Department;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->actingAs(User::factory()->role('superadmin')->create());
    $this->project = makeProject('Administration');
});
test('department directory creates updates lists and removes memberships', function () {
    $this->post(route('departments.store'), ['name' => 'Accounts', 'project_id' => $this->project->id])->assertSessionHasNoErrors();
    $department = Department::sole();
    expect($department->name)->toBe('Accounts');
    $this->put(route('departments.update', $department), ['name' => 'Purchasing', 'project_id' => $this->project->id, 'is_active' => false])->assertSessionHasNoErrors();
    $this->get(route('departments'))->assertOk()->assertInertia(fn ($page) => $page->where('departments.0.name', 'Purchasing'));
    expect(Department::getForProject(null))->toBe([])->and(Department::getForProject($this->project->id))->toBe([]);
    $department->refresh()->update(['is_active' => true]);
    expect(Department::getForProject($this->project->id))->toBe([$department->id => 'Purchasing'])->and(Department::activeList())->toBe(['Purchasing']);
    $this->delete(route('departments.delete', $department))->assertSessionHasNoErrors();
    expect(Department::count())->toBe(0);
});

test('directory rejects equivalent project names and archives projects and departments that have links', function () {
    $project = makeProject('Проект Альфа');
    $this->post(route('projects.store'), ['name' => '  проект альфа  '])->assertSessionHasErrors('name');
    $this->put(route('projects.update', $this->project), ['name' => '  проект альфа  '])->assertSessionHasErrors('name');
    expect($this->project->fresh()->name)->toBe('Administration');
    $person = User::factory()->role('requester')->create();
    $department = Department::create(['project_id' => $project->id, 'name' => 'Office']);
    $person->projects()->attach($project);
    $person->departments()->attach($department);
    $this->delete(route('departments.delete', $department))->assertSessionHasNoErrors();
    $this->delete(route('projects.delete', $project))->assertSessionHasNoErrors();
    expect((bool) $department->fresh()->is_active)->toBeFalse()->and((bool) $project->fresh()->is_active)->toBeFalse()
        ->and($person->departments()->whereKey($department->id)->exists())->toBeTrue();
});

test('project name check reports historical duplicates including archived names without changing rows', function () {
    $project = makeProject('Проект Альфа');
    $archived = Project::create(['name' => "\tпроект альфа ", 'is_active' => false]);
    $this->artisan('projects:name-check')
        ->expectsOutput("Duplicate project IDs: {$project->id}, {$archived->id}")
        ->assertFailed();
    expect($archived->fresh()->name)->toBe("\tпроект альфа ")
        ->and((bool) $archived->fresh()->is_active)->toBeFalse();

    $archived->update(['name' => 'Проект Бета']);
    $this->artisan('projects:name-check')->expectsOutput('Project names are unique.')->assertSuccessful();
});

test('new department links require the project assignment in the same change', function () {
    $admin = User::factory()->role('superadmin')->create();
    $person = User::factory()->role('requester')->create();
    $department = Department::create(['project_id' => $this->project->id, 'name' => 'Office', 'is_active' => true]);
    $users = app(\App\Services\UserAdministration::class);
    expect(fn () => $users->update($admin, $person->id, [], [], [$department->id]))->toThrow(\Illuminate\Validation\ValidationException::class);
    $users->update($admin, $person->id, [], [$this->project->id], [$department->id]);
    expect($person->departments()->whereKey($department->id)->exists())->toBeTrue();
});

test('directory changes refuse an administrator whose access was revoked at the workflow lock', function (string $route, string $method) {
    $actor = User::factory()->role('admin')->create();
    $department = Department::create(['name' => 'Original', 'project_id' => $this->project->id]);
    $this->actingAs($actor);
    $this->partialMock(\App\Services\ApprovalWorkflowLock::class)->shouldReceive('acquire')->once()
        ->andReturnUsing(fn () => $actor->fresh()->update(['is_active' => false]));
    $record = $method === 'POST' ? [] : [str_starts_with($route, 'projects') ? $this->project->id : $department->id];

    $this->json($method, route($route, $record), ['name' => 'Changed', 'project_id' => $this->project->id])->assertForbidden();

    expect($this->project->fresh()->name)->toBe('Administration')
        ->and($department->fresh()->name)->toBe('Original')
        ->and(Department::count())->toBe(1)
        ->and(\App\Models\Project::count())->toBe(1);
})->with([
    ['projects.store', 'POST'], ['projects.update', 'PUT'], ['projects.delete', 'DELETE'],
    ['departments.store', 'POST'], ['departments.update', 'PUT'], ['departments.delete', 'DELETE'],
]);
test('supplier directory import reports duplicates empty rows and valid rows', function (bool $empty) {
    Supplier::create(['name' => 'Existing']);
    $text = $empty ? "name;inn;description\n" : "name;inn;description\nNew vendor;123;\nExisting;;\n;321;\nOther vendor;;Description\n";
    $response = $this->postJson(route('suppliers.import'), ['file' => UploadedFile::fake()->createWithContent('vendors.csv', $text)]);
    if ($empty) {
        $response->assertUnprocessable()->assertJsonValidationErrors('file');

        return;
    }
    $preview = $response->assertOk()->assertJsonPath('add_count', 2)->assertJsonPath('skip_count', 2)->json();
    expect(Supplier::count())->toBe(1);
    $this->postJson(route('suppliers.import-confirm'), ['token' => $preview['token']])->assertOk()->assertJsonPath('imported', 2);
    expect(Supplier::count())->toBe(3);
})->with([true, false]);
test('supplier directory edits filters and removes an unreferenced entry', function () {
    $this->post(route('suppliers.store'), ['name' => 'Find vendor', 'inn' => '123', 'description' => 'Original'])->assertSessionHasNoErrors();
    $supplier = Supplier::sole();
    $this->put(route('suppliers.update', $supplier), ['name' => 'Find vendor', 'inn' => '456', 'description' => 'Edited', 'is_active' => false])->assertSessionHasNoErrors();
    $this->get(route('suppliers', ['search' => '456', 'active' => '0']))->assertOk()->assertInertia(fn ($page) => $page->has('suppliers.data', 1)->where('suppliers.data.0.description', 'Edited'));
    $this->delete(route('suppliers.destroy', $supplier))->assertSessionHasNoErrors();
    expect(Supplier::count())->toBe(0);
});

test('supplier creation from a supply request copies directory details and respects explicit selection', function (bool $create) {
    $user = User::factory()->role('requester')->create();
    $request = \App\Models\ApprovalRequest::create(['name' => 'Supply entry', 'type' => 'supply', 'status' => 'pending_supply', 'project_id' => $this->project->id, 'applicant_id' => $user->id, 'supplier_name' => 'Original vendor']);
    $data = $create ? ['create_from_name' => true, 'inn' => '123', 'description' => 'Imported from supply'] : ['supplier_id' => Supplier::create(['name' => 'Selected vendor', 'inn' => '456'])->id];
    $this->post(route('suppliers.attach', $request), $data)->assertSessionHasNoErrors();
    expect($request->fresh()->supplier_id)->not->toBeNull()->and(Supplier::count())->toBe(1);
})->with([true, false]);

test('supplier CSV import uses heading names and imports actual spreadsheet data', function () {
    $file = UploadedFile::fake()->createWithContent('suppliers.csv', "name,inn,description\nCSV Vendor,123456789,Imported description\n");
    $preview = $this->postJson(route('suppliers.import'), ['file' => $file])->assertOk()->json();
    $this->postJson(route('suppliers.import-confirm'), ['token' => $preview['token']])->assertOk();
    expect(Supplier::where('name', 'CSV Vendor')->sole()->inn)->toBe('123456789');
});
