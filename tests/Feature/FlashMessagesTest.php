<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\RequestDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->author = makeUserWithRole('requester');
});

function flashDraft(): RequestDraft
{
    return RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => test()->author->id, 'payload' => ['type' => 'approval']]);
}

test('a success confirmation reaches the next page exactly once', function () {
    $this->actingAs($this->author)
        ->delete(route('request-drafts.destroy', flashDraft()->id), ['version' => 1])
        ->assertRedirect(route('request-drafts.index'));

    $this->get(route('request-drafts.index'))->assertInertia(fn (Assert $page) => $page
        ->where('flash.success', 'Черновик удалён.'));
    $this->get(route('request-drafts.index'))->assertInertia(fn (Assert $page) => $page
        ->where('flash.success', null));
});

test('a partial reload after the redirect still carries the confirmation', function () {
    $this->actingAs($this->author)
        ->delete(route('request-drafts.destroy', flashDraft()->id), ['version' => 1])
        ->assertRedirect();
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create(route('request-drafts.index'))),
        'X-Inertia-Partial-Component' => 'RequestDrafts/Index',
        'X-Inertia-Partial-Data' => 'drafts',
    ];

    $this->get(route('request-drafts.index'), $headers)
        ->assertJsonPath('props.flash.success', 'Черновик удалён.');
});

test('pages without a confirmation share an empty flash', function () {
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('flash', ['success' => null]));
});
