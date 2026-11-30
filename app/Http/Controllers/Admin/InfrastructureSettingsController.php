<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\InfrastructureSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class InfrastructureSettingsController extends Controller
{
    public function edit(Request $request, InfrastructureSettings $settings, string $section)
    {
        try {
            $values = $settings->publicSection($section);
            $unavailable = false;
        } catch (Throwable) {
            $values = [];
            $unavailable = true;
        }
        if ($section === 'logging' && ! $values) {
            $values = ['channel' => in_array(config('logging.default'), ['stderr', 'stack'], true) ? config('logging.default') : 'daily',
                'level' => config('logging.channels.daily.level', 'warning'),
                'days' => (int) config('logging.channels.daily.days', 14),
                'slow_request_ms' => (int) config('observability.slow_request_ms', 2000),
                'sentry_enabled' => (bool) (config('sentry.dsn') || config('observability.frontend_dsn')),
                'backend_dsn_configured' => (bool) config('sentry.dsn'),
                'frontend_dsn_configured' => (bool) config('observability.frontend_dsn')];
        }

        $response = Inertia::render('Dashboard/InfrastructureSettings', [
            'section' => $section, 'settings' => $values, 'unavailable' => $unavailable,
            'sentryTestId' => $section === 'logging' ? $request->session()->get('sentry_test_id') : null,
            'status' => $section === 'remote' ? $settings->remoteStatus() : null,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function update(Request $request, InfrastructureSettings $settings, string $section)
    {
        $data = $section === 'logging' ? $request->validate([
            'channel' => ['required', Rule::in(['daily', 'stderr', 'stack'])],
            'level' => ['required', Rule::in(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])],
            'days' => ['required', 'integer', 'between:1,365'],
            'slow_request_ms' => ['required', 'integer', 'between:100,120000'],
            'sentry_enabled' => ['required', 'boolean'],
            'backend_dsn' => ['nullable', 'string', 'max:512', 'regex:~^https://[a-zA-Z0-9]+@[a-zA-Z0-9.-]+\.sentry\.io/[0-9]+$~D'],
            'frontend_dsn' => ['nullable', 'string', 'max:512', 'regex:~^https://[a-zA-Z0-9]+@[a-zA-Z0-9.-]+\.sentry\.io/[0-9]+$~D'],
        ]) : $request->validate([
            'enabled' => ['required', 'boolean'],
            'url' => ['required', 'string', 'max:2048', 'url:https'],
            'username' => ['required', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'password' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/'],
            'repository_password' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/'],
            'repository' => ['required', 'string', 'max:128', 'regex:~^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$~D'],
        ]);
        try {
            $old = $settings->read()[$section] ?? [];
            if ($section === 'remote') {
                $url = parse_url($data['url']);
                $host = $url['host'] ?? '';
                if (isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
                    || (isset($url['port']) && $url['port'] !== 443)
                    || ! str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
                    || preg_match('/[\s\x00-\x1f]/', $data['url'])) {
                    throw ValidationException::withMessages(['url' => 'Укажите публичный HTTPS-адрес WebDAV без учётных данных и параметров.']);
                }
                foreach (['password', 'repository_password'] as $secret) {
                    if (empty($data[$secret]) && empty($old[$secret])) {
                        throw ValidationException::withMessages([$secret => 'Укажите пароль при первоначальной настройке.']);
                    }
                }
                $data['password'] ??= null;
                $data['repository_password'] ??= null;
                $data['enabled'] = (bool) $data['enabled'];
                $data['url'] = rtrim($data['url'], '/').'/';
                // A changed destination or password invalidates any old test result/request.
                $data['request_id'] = null;
                $data['action'] = null;
            } else {
                $data['sentry_enabled'] = (bool) $data['sentry_enabled'];
                $data['days'] = (int) $data['days'];
                $data['slow_request_ms'] = (int) $data['slow_request_ms'];
                // Import existing server DSNs only on the first save; later empty fields preserve saved secrets.
                $data['backend_dsn'] = ($data['backend_dsn'] ?? null) ?: ($old['backend_dsn'] ?? config('sentry.dsn'));
                $data['frontend_dsn'] = ($data['frontend_dsn'] ?? null) ?: ($old['frontend_dsn'] ?? config('observability.frontend_dsn'));
                if ($data['sentry_enabled'] && ! $data['backend_dsn'] && ! $data['frontend_dsn']) {
                    throw ValidationException::withMessages(['backend_dsn' => 'Укажите хотя бы один DSN Sentry.']);
                }
            }
            $settings->save($section, $data);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            return back()->withErrors(['settings' => 'Не удалось сохранить настройки. Проверьте доступность защищённого хранилища.']);
        }
        Log::notice('Infrastructure settings updated', ['user_id' => $request->user()->id, 'section' => $section]);

        return to_route('infrastructure.edit', ['section' => $section]);
    }

    public function testSentry(Request $request)
    {
        if (! config('sentry.dsn')) {
            return back()->withErrors(['settings' => 'Сначала включите Sentry и сохраните серверный DSN.']);
        }
        try {
            $hub = app(\Sentry\State\HubInterface::class);
            $id = $hub->captureMessage('OpenApproval: administrator connection test', \Sentry\Severity::error());
            $flushed = $hub->getClient()?->flush(3);
            if (! $id || $flushed?->getStatus() !== \Sentry\Transport\ResultStatus::success()) {
                throw new \RuntimeException('Delivery not confirmed');
            }
        } catch (Throwable) {
            return back()->withErrors(['settings' => 'SDK не подтвердил отправку. Проверьте DSN и доступ сервера к Sentry.']);
        }
        Log::notice('Sentry connection test requested', ['user_id' => $request->user()->id]);

        return back()->with('sentry_test_id', (string) $id);
    }

    public function check(Request $request, InfrastructureSettings $settings)
    {
        $data = $request->validate(['action' => ['required', Rule::in(['check', 'initialize'])]]);
        try {
            $remote = $settings->read()['remote'] ?? null;
            if (! $remote) {
                return back()->withErrors(['settings' => 'Сначала сохраните подключение Nextcloud.']);
            }
            $settings->requestRemoteCheck($data['action']);
        } catch (Throwable) {
            return back()->withErrors(['settings' => 'Не удалось запланировать проверку подключения.']);
        }
        Log::notice('Offsite connection check requested', ['user_id' => $request->user()->id, 'action' => $data['action']]);

        return to_route('infrastructure.edit', ['section' => 'remote']);
    }
}
