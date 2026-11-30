<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('Russian login identifies its language independently of the server locale', function () {
    config(['app.locale' => 'en']);
    $this->get('/login')->assertOk()->assertSee('<html lang="ru"', false);
    expect(app()->getLocale())->toBe('en');
});

test('forbidden HTML visits retain the HTTP status and offer an allowed destination', function () {
    $user = User::factory()->role('requester')->create();
    $this->actingAs($user)->get('/dashboard/users')
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('errors/ApprovalError')
            ->where('status', 403)
            ->where('homeUrl', '/dashboard')
            ->where('canLogout', false));
});

test('missing pages have a Russian recovery screen for guests', function () {
    $this->get('/missing-page-for-interface-test')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->component('errors/ApprovalError')
            ->where('status', 404)
            ->where('title', 'Страница не найдена')
            ->where('homeUrl', '/login'));
});

test('JSON authorization failures stay JSON and keep their status', function () {
    $user = User::factory()->role('requester')->create();
    $this->actingAs($user)->getJson('/dashboard/users')
        ->assertForbidden()->assertJsonStructure(['message']);
});

test('pending accounts can sign out from the recovery screen without bypassing approval', function () {
    $user = User::factory()->create(['account_status' => 'pending']);
    $this->actingAs($user)->get('/dashboard')
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('errors/ApprovalError')
            ->where('canLogout', true)
            ->where('description', 'Ваш аккаунт не одобрен. Обратитесь к администратору.'));
});

test('user creation explains required fields in Russian without creating an account', function () {
    $admin = User::factory()->role('superadmin')->create();
    $before = User::count();
    $this->actingAs($admin)->from('/dashboard/users')->post(route('users.store'), [])
        ->assertRedirect('/dashboard/users')
        ->assertSessionHasErrors([
            'full_name' => 'Укажите полное имя пользователя.',
            'phone' => 'Укажите номер телефона.',
            'role' => 'Выберите роль пользователя.',
        ]);
    expect(User::count())->toBe($before);
});

test('Inertia navigation receives a forbidden page instead of an invalid HTML response', function () {
    $user = User::factory()->role('requester')->create();
    $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create('/dashboard/users'));
    $this->actingAs($user)->get('/dashboard/users', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
        ->assertForbidden()
        ->assertJsonPath('component', 'errors/ApprovalError')
        ->assertJsonPath('props.status', 403);
});
