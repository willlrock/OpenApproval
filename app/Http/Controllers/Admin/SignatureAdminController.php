<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ApprovalRouteRecovery;
use App\Services\UserAccessAuditTrail;
use App\Services\UserAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SignatureAdminController extends Controller
{
    public function show(Request $request, int $id)
    {
        $user = User::findOrFail($id);
        app(UserAdministration::class)->assertCanManage($request->user(), $user);
        abort_unless($user->signature_path && Storage::disk('local')->exists($user->signature_path), 404);

        return response()->file(Storage::disk('local')->path($user->signature_path), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function uploadSignature(Request $request, int $id)
    {
        $request->validate(['signature' => 'required|image|mimes:png,jpg,jpeg|max:2048']);
        app(UserAdministration::class)->transaction($request->user(), $id, function (User $user) use ($request) {
            $reason = $this->validateChangeReason($request, $user);
            try {
                $path = $request->file('signature')->store('signatures', 'local');
                if (! $path || ! Storage::disk('local')->exists($path)) {
                    throw \League\Flysystem\UnableToWriteFile::atLocation('signatures');
                }
            } catch (\League\Flysystem\FilesystemException) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'signature' => 'Не удалось сохранить подпись. Прежняя подпись сохранена. Повторите загрузку.',
                ]);
            }
            \App\Support\TransactionalPrivateFile::deleteOnRollback($path);
            $oldPath = $user->signature_path;
            try {
                $user->update(['signature_path' => $path]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }
            if ($oldPath) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($oldPath));
            }
            app(UserAccessAuditTrail::class)->recordSignatureChange($request->user(), $user, $oldPath ? 'replaced' : 'uploaded', $reason);
        });

        return back()->with('success', 'Подпись загружена');
    }

    public function deleteSignature(Request $request, int $id)
    {
        app(UserAdministration::class)->transaction($request->user(), $id, function (User $user) use ($request) {
            $path = $user->signature_path;
            $reason = $this->validateChangeReason($request, $user);
            $user->update(['signature_path' => null]);
            app(ApprovalRouteRecovery::class)->accessChanged($user->fresh(), $request->user());
            if ($path) {
                app(UserAccessAuditTrail::class)->recordSignatureChange($request->user(), $user, 'removed', $reason);
                DB::afterCommit(fn () => Storage::disk('local')->delete($path));
            }
        });

        return back()->with('success', 'Подпись удалена');
    }

    private function validateChangeReason(Request $request, User $target): ?string
    {
        $required = $target->signature_path && $request->user()->id !== $target->id;
        $input = $request->validate(['signature_reason' => [$required ? 'required' : 'nullable', 'string', 'max:1000']], [
            'signature_reason.required' => 'Укажите причину изменения подписи другого пользователя.',
        ]);

        return $input['signature_reason'] ?? null;
    }
}
