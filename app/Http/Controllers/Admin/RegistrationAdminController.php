<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\RegistrationReview;
use App\Services\UserAdministration;
use Illuminate\Http\Request;
use Inertia\Inertia;
use SergiX44\Nutgram\Nutgram;

class RegistrationAdminController extends Controller
{
    public function registrations(Request $request, UserAdministration $administration)
    {
        $request->validate(['search' => 'nullable|string|max:255']);
        $query = User::query();

        if ($request->filled('status')) {
            $query->where('account_status', $request->status);
        } else {
            $query->where('account_status', 'pending');
        }

        if ($request->filled('search')) {
            $query->search($request->search, includePhone: true);
        }

        $query->with(['departments', 'roleRelation:id,name']);
        $rejectionReasons = RegistrationReview::reasonLabels('ru');

        $users = $query->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($u) => [
                'id' => $u->id,
                'telegram_id' => $u->telegram_id,
                'full_name' => $u->full_name,
                'title' => $u->title,
                'registration_token' => $u->registration_token,
                'rejection_reason' => $rejectionReasons[$u->registration_rejection_reason] ?? null,
                'username' => $u->username,
                'phone' => $u->phone,
                'department' => $u->departments->pluck('name')->implode(', ') ?: null,
                'department_label' => $u->departments->pluck('name')->implode(', ') ?: null,
                'account_status' => $u->account_status,
                'can_edit_name' => $administration->canRename($request->user(), $u),
                'signature_url' => $u->signature_path && (! $u->isSuperAdmin() || $request->user()->isSuperAdmin()) ? route('users.signature.show', $u->id) : null,
                'created_at' => $u->created_at?->format('d.m.Y H:i'),
            ]);

        $pendingCount = User::where('account_status', 'pending')->count();
        $approvedCount = User::where('account_status', 'approved')->count();
        $rejectedCount = User::where('account_status', 'rejected')->count();
        // Users who tapped /start but never finished the registration wizard.
        $newCount = User::where('account_status', 'new')->count();

        $roles = Role::orderBy('name')->get();
        $projects = \App\Models\Project::where('is_active', true)->orderBy('name')->get();
        $departments = \App\Models\Department::active()
            ->with('project')
            ->orderBy('project_id')
            ->get();

        return Inertia::render('Dashboard/Registrations', [
            'users' => $users,
            'filters' => $request->only(['status', 'search']),
            'counts' => compact('pendingCount', 'approvedCount', 'rejectedCount', 'newCount'),
            'roles' => $roles,
            'projects' => $projects,
            'departments' => $departments,
            'rejectionReasons' => $rejectionReasons,
        ]);
    }

    public function approveRegistration(Request $request, $id)
    {
        $request->validate([
            'role_id' => 'required|exists:roles,id',
            'expected_status' => 'sometimes|required|in:pending,rejected',
            'title' => 'nullable|string|max:100',
            'registration_token' => 'nullable|string|size:16',
            'project_ids' => 'required|array',
            'project_ids.*' => 'exists:projects,id',
            'department_ids' => 'required|array',
            'department_ids.*' => 'exists:departments,id',
        ]);

        // Role hierarchy: only superadmin can assign admin/superadmin roles
        $actingUser = auth()->user();
        $assignedRole = Role::findOrFail($request->role_id);
        if (Role::isAdministrative($assignedRole->name) && ! $actingUser->isSuperAdmin()) {
            return back()->withErrors(['role_id' => 'Только суперадмин может назначать роль администратора.']);
        }

        $updateData = [
            'role_id' => $request->role_id,
        ];
        if ($request->has('title')) {
            $updateData['title'] = $request->title;
        }

        [$user, $temporaryPassword] = app(UserAdministration::class)->approveRegistration($request->user(), $id, $updateData,
            $request->project_ids, $request->department_ids, $request->input('expected_status'), $request->registration_token);

        // Notify via Telegram
        try {
            $bot = app(Nutgram::class);
            $userLang = $user->lang ?? 'ru';
            $groupKeyboard = app(\App\Services\TelegramChannelInvitation::class)->keyboard($userLang);
            app(\App\Services\TelegramNotificationMessage::class)->sendTranslated(
                $bot, 'notifications.registration_approved', [
                    'login' => route('login'),
                    'recovery' => route('password.request'),
                ], $userLang, $user->telegram_id, $groupKeyboard
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('registration.notification_failed', ['user_id' => $user->id, 'exception_type' => $e::class, 'error_code' => $e->getCode()]);
        }

        return back()->with('success', "Пользователь {$user->full_name} одобрен")
            ->with('temporary_credential', $temporaryPassword ? ['name' => $user->full_name, 'password' => $temporaryPassword] : null);
    }

    public function rejectRegistration(Request $request, $id)
    {
        $request->validate(['reason' => 'nullable|string|max:20', 'registration_token' => 'nullable|string|size:16']);
        $user = app(UserAdministration::class)->rejectRegistration($request->user(), $id, $request->reason, $request->registration_token);
        app(RegistrationReview::class)->notifyRejected($user);

        return back()->with('success', "Пользователь {$user->full_name} отклонён");
    }
}
