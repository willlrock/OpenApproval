<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Project;
use App\Services\UserAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DepartmentAdminController extends Controller
{
    public function departments()
    {
        $departments = Department::with('project:id,name')
            ->withCount('users')
            ->orderBy('project_id')
            ->orderBy('name')
            ->get()
            ->map(fn ($d) => [
                'id' => $d->id,
                'name' => $d->name,
                'is_active' => $d->is_active,
                'project_id' => $d->project_id,
                'project_name' => $d->project?->name,
                'users_count' => $d->users_count,
            ]);

        $projects = Project::where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return Inertia::render('Dashboard/Departments', [
            'departments' => $departments,
            'projects' => $projects,
        ]);
    }

    public function storeDepartment(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100',
            'project_id' => 'required|exists:projects,id',
        ], $this->validationMessages());

        DB::transaction(function () use ($request) {
            app(UserAdministration::class)->lockAuthorizedAdministrator($request->user());
            Project::lockForUpdate()->findOrFail($request->project_id);
            Department::create([
                'name' => $request->name,
                'project_id' => $request->project_id,
                'is_active' => $request->boolean('is_active', true),
            ]);
        });

        return back()->with('success', 'Департамент создан');
    }

    public function updateDepartment(Request $request, $id)
    {
        Department::findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:100',
            'project_id' => 'required|exists:projects,id',
        ], $this->validationMessages());

        DB::transaction(function () use ($request, $id) {
            app(UserAdministration::class)->lockAuthorizedAdministrator($request->user());
            Project::lockForUpdate()->findOrFail($request->project_id);
            $dept = Department::lockForUpdate()->findOrFail($id);
            if ($dept->project_id !== (int) $request->project_id && $dept->users()->exists()) {
                throw ValidationException::withMessages(['project_id' => 'Нельзя перенести департамент с участниками в другой проект. Сначала измените назначения сотрудников.']);
            }
            $dept->update([
                'name' => $request->name,
                'project_id' => $request->project_id,
                'is_active' => $request->boolean('is_active', true),
            ]);
        });

        return back()->with('success', 'Департамент обновлён');
    }

    public function deleteDepartment(Request $request, $id)
    {
        $deleted = DB::transaction(function () use ($request, $id) {
            app(UserAdministration::class)->lockAuthorizedAdministrator($request->user());
            $department = Department::lockForUpdate()->findOrFail($id);
            if ($department->users()->exists()) {
                $department->update(['is_active' => false]);

                return false;
            }
            $department->delete();

            return true;
        });

        return back()->with('success', $deleted ? 'Департамент удалён' : 'Департамент архивирован');
    }

    private function validationMessages(): array
    {
        return [
            'name.required' => 'Укажите название департамента.',
            'name.string' => 'Название департамента должно быть текстом.',
            'name.max' => 'Название департамента должно содержать не больше 100 символов.',
            'project_id.required' => 'Выберите проект.',
            'project_id.exists' => 'Выбранный проект недоступен. Выберите другой проект.',
        ];
    }
}
