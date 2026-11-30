<?php

use App\Models\RequestDraft;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->author = makeUserWithRole('requester');
});

function feedbackDraft(?int $userId = null, array $attributes = []): RequestDraft
{
    return RequestDraft::create($attributes + ['id' => (string) Str::uuid(), 'user_id' => $userId ?? test()->author->id, 'payload' => ['type' => 'approval']]);
}

test('deleting a draft changed in another tab returns an error the dialog can show', function () {
    $draft = feedbackDraft();
    $draft->increment('version');

    $this->actingAs($this->author)
        ->from(route('request-drafts.index'))
        ->delete(route('request-drafts.destroy', $draft->id), ['version' => 1])
        ->assertRedirect(route('request-drafts.index'))
        ->assertSessionHasErrors(['draft']);

    expect(RequestDraft::whereKey($draft->id)->exists())->toBeTrue();
});

test('deleting a draft that was already sent explains it instead of failing', function () {
    $sent = \App\Models\ApprovalRequest::create([
        'applicant_id' => $this->author->id, 'project_id' => makeProject()->id,
        'type' => 'approval', 'name' => 'Sent from another tab', 'status' => 'pending_approval',
    ]);
    $draft = feedbackDraft(attributes: ['submitted_request_id' => $sent->id]);

    $this->actingAs($this->author)
        ->delete(route('request-drafts.destroy', $draft->id), ['version' => 1])
        ->assertRedirect(route('request-drafts.index'))
        ->assertSessionHasErrors(['draft']);

    expect(RequestDraft::whereKey($draft->id)->exists())->toBeTrue();
});

test('deleting a draft that is already gone returns to the list with a notice', function () {
    $draft = feedbackDraft();
    $draft->delete();

    $this->actingAs($this->author)
        ->delete(route('request-drafts.destroy', $draft->id), ['version' => 1])
        ->assertRedirect(route('request-drafts.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Черновик уже удалён.');
});

test('another users draft is never deleted from the page either', function () {
    $foreign = feedbackDraft(makeUserWithRole('requester')->id);

    $this->actingAs($this->author)
        ->delete(route('request-drafts.destroy', $foreign->id), ['version' => 1])
        ->assertRedirect(route('request-drafts.index'));

    expect(RequestDraft::whereKey($foreign->id)->exists())->toBeTrue();
});

test('json clients keep the plain conflict and not found answers', function () {
    $draft = feedbackDraft();
    $this->actingAs($this->author)
        ->deleteJson(route('request-drafts.destroy', $draft->id), ['version' => 9])
        ->assertConflict();
    $this->deleteJson(route('request-drafts.destroy', (string) Str::uuid()), ['version' => 1])
        ->assertNotFound();
});

test('a missing version stays a validation error', function () {
    $draft = feedbackDraft();
    $this->actingAs($this->author)
        ->from(route('request-drafts.index'))
        ->delete(route('request-drafts.destroy', $draft->id))
        ->assertSessionHasErrors(['version']);

    expect(RequestDraft::whereKey($draft->id)->exists())->toBeTrue();
});
