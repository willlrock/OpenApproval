<?php

namespace App\Http\Controllers;

use App\Services\TrancheWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CashHandoverController extends Controller
{
    public function __invoke(Request $request, int $id, int $trancheId, TrancheWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'action' => 'required|in:confirm,dispute',
            'token' => 'required|regex:/\A[a-f0-9]{24}\z/',
        ]);
        try {
            $workflow->cashRecipientAction($request->user(), $id, $trancheId, $data['token'], $data['action']);
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 409) {
                throw $error;
            }
            throw ValidationException::withMessages(['cash_handover' => 'Состояние выдачи изменилось. Закройте окно и проверьте карточку транша.']);
        }

        return back()->with('success', $data['action'] === 'confirm' ? 'Получение подтверждено' : 'Возражение передано в финансовый отдел');
    }
}
