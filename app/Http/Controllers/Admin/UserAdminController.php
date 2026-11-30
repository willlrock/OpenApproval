<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\UserAdministration;
use Illuminate\Http\Request;
use Inertia\Inertia;

class UserAdminController extends Controller
{
    private const VALIDATION_MESSAGES = [
        'full_name.required' => 'Укажите полное имя пользователя.',
        'phone.required' => 'Укажите номер телефона.',
        'role.required' => 'Выберите роль пользователя.',
        'role.exists' => 'Выберите доступную роль пользователя.',
        'project_ids.*.exists' => 'Выберите доступные проекты.',
        'department_ids.*.exists' => 'Выберите доступные департаменты.',
        'string' => 'Поле «:attribute» должно содержать текст.',
        'max.string' => 'Поле «:attribute»: не более :max символов.',
        'array' => 'Поле «:attribute» должно содержать список выбранных значений.',
    ];

    private const VALIDATION_ATTRIBUTES = [
        'full_name' => 'Полное имя',
        'phone' => 'Номер телефона',
        'role' => 'Роль',
        'title' => 'Должность',
        'project_ids' => 'Проекты',
        'department_ids' => 'Департаменты',
    ];

    public function users(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:255']);
        $query = User::query();

        if (in_array($request->query('active'), ['1', '0'], true)) {
            $query->where('is_active', $request->query('active') === '1');
        } elseif ($request->query('active') === 'telegram_blocked') {
            $query->withBlockedTelegramBot();
        }

        if ($request->filled('role')) {
            $query->whereHas('roleRelation', function ($q) use ($request) {
                $q->where('name', $request->role);
            });
        }
        if ($request->filled('search')) {
            $query->search($request->search);
        }

        $users = $query->join('roles', 'users.role_id', '=', 'roles.id')
            ->select('users.*', 'roles.name as role_name')
            ->with(['roleRelation:id,name', 'projects:id,name', 'departments:id,name,project_id'])
            ->withCount(['approvalRequests as requests_count'])
            ->withCount(['requestApprovals as approvals_count' => fn ($q) => $q->whereNotNull('action_date')])
            ->orderBy('roles.name')
            ->orderBy('users.full_name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($u) => [
                'id' => $u->id,
                'is_active' => $u->is_active,
                'can_manage_activation' => $request->user()->id !== $u->id
                    && ($request->user()->isSuperAdmin() || ! $u->isAdmin()),
                'telegram_id' => $u->telegram_id,
                'telegram_bot_blocked_at' => $u->hasBlockedTelegramBot() ? $u->telegram_bot_blocked_at->toIso8601String() : null,
                'full_name' => $u->full_name,
                'username' => $u->username,
                'phone' => $u->phone,
                'role' => $u->role,
                'title' => $u->title,
                'signature_url' => $u->signature_path && (! $u->isSuperAdmin() || $request->user()->isSuperAdmin()) ? route('users.signature.show', $u->id) : null,
                'created_at' => $u->created_at?->format('d.m.Y H:i'),
                'requests_count' => $u->getAttribute('requests_count'),
                'approvals_count' => $u->getAttribute('approvals_count'),
                'project_ids' => $u->projects->pluck('id')->toArray(),
                'department_ids' => $u->departments->pluck('id')->toArray(),
                'department_project_ids' => $u->departments->pluck('project_id', 'id')->all(),
            ]);

        $roles = Role::orderBy('name')->get(['id', 'name']);
        $projects = Project::where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $departments = Department::active()->with('project:id,name')->orderBy('project_id')->get(['id', 'project_id', 'name']);

        return Inertia::render('Dashboard/Users', [
            'users' => $users,
            'telegramBlockedCount' => User::withBlockedTelegramBot()->count(),
            'filters' => $request->only(['role', 'search', 'active']),
            'roles' => $roles,
            'projects' => $projects,
            'departments' => $departments,
        ]);
    }

    public function storeUser(Request $request)
    {
        $request->validate([
            'full_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:30', new \App\Rules\UniquePhone],
            'role' => 'required|string|exists:roles,name',
            'title' => 'nullable|string|max:255',
            'project_ids' => 'nullable|array',
            'project_ids.*' => 'exists:projects,id',
            'department_ids' => 'nullable|array',
            'department_ids.*' => 'exists:departments,id',
        ], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES);

        // Only superadmin can create admin/superadmin users
        $actingUser = auth()->user();
        if (Role::isAdministrative($request->role) && ! $actingUser->isSuperAdmin()) {
            return back()->withErrors(['role' => 'Только суперадмин может создавать администраторов.']);
        }

        $role = Role::where('name', $request->role)->firstOrFail();

        $temporaryPassword = app(\App\Services\PasswordChangeService::class)->temporaryPassword();
        $user = app(\App\Services\PhoneIdentity::class)->persist(function () use ($request, $role, $temporaryPassword) {
            app(\App\Services\UserAdministration::class)->lockAdministrators();
            $actor = $request->user()->fresh();
            abort_unless($actor->isApproved() && $actor->isAdmin(), 403);
            abort_if(Role::isAdministrative($role->name) && ! $actor->isSuperAdmin(), 403);
            $user = User::create([
                'full_name' => $request->full_name,
                'phone' => $request->phone,
                'title' => $request->title,
                'role_id' => $role->id,
                'account_status' => 'approved',
                'password' => $temporaryPassword,
                'password_change_required' => true,
            ]);

            if ($request->filled('project_ids')) {
                $user->projects()->sync($request->project_ids);
            }
            if ($request->filled('department_ids')) {
                app(UserAdministration::class)->syncDepartments($user, $request->department_ids);
            }
            app(\App\Services\UserAccessAuditTrail::class)->record($actor, $user->fresh(), null);

            return $user;
        });

        return back()->with('success', "Пользователь {$user->full_name} создан")
            ->with('temporary_credential', ['name' => $user->full_name, 'password' => $temporaryPassword]);
    }

    public function updateUser(Request $request, $id, UserAdministration $administration)
    {
        $request->validate([
            'full_name' => 'sometimes|required|string|max:255',
            'phone' => ['sometimes', 'required', 'string', 'max:30', new \App\Rules\UniquePhone((int) $id)],
            'role' => 'sometimes|required|string|exists:roles,name',
            'title' => 'nullable|string|max:255',
            'project_ids' => 'nullable|array',
            'project_ids.*' => 'exists:projects,id',
            'department_ids' => 'nullable|array',
            'department_ids.*' => 'exists:departments,id',
        ], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES);

        $user = User::findOrFail($id);

        if ($request->has('full_name')) {
            $user->full_name = $request->full_name;
        }

        if ($request->has('phone')) {
            $user->phone = $request->phone;
        }

        if ($request->has('role')) {
            $role = Role::where('name', $request->role)->first();
            if ($role) {
                // Only superadmin can assign admin/superadmin roles
                $actingUser = auth()->user();
                if (Role::isAdministrative($role->name) && ! $actingUser->isSuperAdmin()) {
                    return back()->withErrors(['role' => 'Только суперадмин может назначать роль администратора.']);
                }
                $user->role_id = $role->id;
            }
        }

        if ($request->has('title')) {
            $user->title = $request->title;
        }

        $projects = $request->has('project_ids') ? $request->project_ids : null;
        $departments = $request->has('department_ids') ? $request->department_ids : null;
        if (array_keys($user->getDirty()) === ['full_name'] && $projects === null && $departments === null) {
            // A name-only correction keeps access and credentials intact, so peer admins and applicants can be renamed too.
            $administration->rename($request->user(), $user->id, $user->full_name);

            return back()->with('success', 'ФИО сохранено');
        }

        [$user, $temporaryPassword] = app(\App\Services\PhoneIdentity::class)->persist(fn () => $administration->updateWithMissingCredential($request->user(), $user->id, $user->getDirty(),
            $projects, $departments));

        return back()->with('success', 'Пользователь обновлён')
            ->with('temporary_credential', $temporaryPassword ? ['name' => $user->full_name, 'password' => $temporaryPassword] : null);
    }

    public function updateName(Request $request, int $id, UserAdministration $administration)
    {
        $data = $request->validate(
            ['full_name' => 'required|string|max:255'],
            self::VALIDATION_MESSAGES,
            self::VALIDATION_ATTRIBUTES,
        );
        $administration->rename($request->user(), $id, $data['full_name']);

        return back()->with('success', 'ФИО сохранено');
    }

    public function updateActivation(Request $request, $id)
    {
        $data = $request->validate([
            'is_active' => 'required|boolean',
            'telegram_blocked_only' => 'sometimes|boolean',
        ]);
        $active = (bool) $data['is_active'];
        app(\App\Services\AccountActivation::class)->update($request->user(), (int) $id, $active, (bool) ($data['telegram_blocked_only'] ?? false));

        return back()->with('success', $active ? 'Аккаунт активирован' : 'Аккаунт деактивирован. История сохранена.');
    }
}
