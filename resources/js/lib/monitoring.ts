import type { ErrorEvent } from '@sentry/vue';
import { init } from '@sentry/vue';
import type { App } from 'vue';

// Only static route templates leave the browser. IDs, search terms and hashes
// are never copied into the event, including for unrecognized endpoints.
const networkRoutes: [RegExp, string][] = [
    [/^\/dashboard\/(requests|my-requests|my-approvals)\/?$/, 'request-list'],
    [/^\/dashboard\/requests\/\d+\/?$/, 'request-detail'],
    [
        /^\/dashboard\/requests\/\d+\/(approve|reject|add-approver|restore|attach-supplier)\/?$/,
        'request-decision',
    ],
    [/^\/request-drafts\/?$/, 'draft-list'],
    [/^\/request-drafts\/[a-zA-Z0-9-]+\/?$/, 'draft-detail'],
    [/^\/request-drafts\/[a-zA-Z0-9-]+\/submit\/?$/, 'draft-submit'],
    [
        /^\/request-drafts\/[a-zA-Z0-9-]+\/files(?:\/[a-zA-Z0-9-]+(?:\/analyze)?)?\/?$/,
        'draft-file',
    ],
    [
        /^\/request-submissions\/[a-zA-Z0-9-]+(?:\/(copy|revise))?\/?$/,
        'submission',
    ],
    [
        /^\/finance\/requests(?:\/\d+(?:\/tranches\/\d+)?)?\/?$/,
        'finance-request',
    ],
    [/^\/supply\/requests(?:\/\d+)?\/?$/, 'supply-request'],
    [
        /^\/dashboard\/(users|suppliers|projects|departments)(?:\/\d+)?\/?$/,
        'directory',
    ],
    [/^\/(login|logout|sanctum\/csrf-cookie)\/?$/, 'authentication'],
];

function networkDiagnostic(original: unknown) {
    if (!original || typeof original !== 'object') return undefined;
    const error = original as {
        isAxiosError?: boolean;
        code?: string;
        config?: { method?: string; url?: string; baseURL?: string };
        response?: { status?: number };
    };
    if (!error.isAxiosError || error.code !== 'ERR_NETWORK') return undefined;

    let route = 'other';
    let target = 'unknown';
    if (typeof error.config?.url === 'string') {
        const base = new URL(
            error.config.baseURL || '/',
            window.location.origin,
        );
        const url = new URL(error.config.url, base);
        target =
            url.origin === window.location.origin ? 'same-origin' : 'external';
        if (target === 'same-origin') {
            route =
                networkRoutes.find(([pattern]) =>
                    pattern.test(url.pathname),
                )?.[1] || 'other';
        }
    }
    const method = error.config?.method?.toUpperCase();
    const status = error.response?.status;
    return {
        route,
        method:
            method && /^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)$/.test(method)
                ? method
                : 'unknown',
        target,
        online: typeof navigator.onLine === 'boolean' ? navigator.onLine : null,
        http_status:
            typeof status === 'number' &&
            Number.isInteger(status) &&
            status >= 0 &&
            status <= 599
                ? status
                : null,
    };
}

function scrubText(value: string): string {
    return value
        .replace(/\b\d{6,}:[A-Za-z0-9_-]{20,}\b/g, '[REDACTED]')
        .replace(/\b(Bearer|Basic)\s+[A-Za-z0-9+/=._-]+/gi, '$1 [REDACTED]')
        .replace(/([?&](?:[^=&#\s]+)=)[^&#\s]*/g, '$1[REDACTED]')
        .replace(
            /((?:password|secret|token|authorization|cookie|api[_-]?key)\s*[:=]\s*)\S+/gi,
            '$1[REDACTED]',
        )
        .slice(0, 4096);
}

export function scrubBrowserEvent(
    event: ErrorEvent,
    pathname: string,
    originalException?: unknown,
): ErrorEvent | null {
    if (/^\/tracker(?:\/|$)/.test(pathname)) return null;

    let network;
    try {
        network = networkDiagnostic(originalException);
    } catch {
        // Malformed error metadata must not discard the original error report.
    }

    // Allowlist the outgoing envelope; never send Inertia props, form fields,
    // breadcrumbs, request URLs, user data or Vue component state.
    return {
        type: undefined,
        event_id: event.event_id,
        timestamp: event.timestamp,
        platform: event.platform,
        level: event.level,
        environment: event.environment,
        release: event.release,
        sdk: event.sdk,
        ...(network ? { contexts: { network } } : {}),
        message: event.message ? scrubText(event.message) : undefined,
        exception: event.exception
            ? {
                  values: event.exception.values?.map((exception) => ({
                      type: exception.type,
                      value: exception.value
                          ? scrubText(exception.value)
                          : undefined,
                      stacktrace: exception.stacktrace
                          ? {
                                frames: exception.stacktrace.frames?.map(
                                    (frame) => ({
                                        filename:
                                            frame.filename?.split(/[?#]/)[0],
                                        function: frame.function,
                                        lineno: frame.lineno,
                                        colno: frame.colno,
                                        in_app: frame.in_app,
                                    }),
                                ),
                            }
                          : undefined,
                  })),
              }
            : undefined,
    };
}

export function initializeMonitoring(app: App): void {
    const meta = (name: string) =>
        document.querySelector<HTMLMetaElement>(`meta[name="${name}"]`)
            ?.content;
    const dsn = meta('sentry-dsn');
    if (!dsn || /^\/tracker(?:\/|$)/.test(window.location.pathname)) return;

    try {
        init({
            app,
            dsn,
            environment: meta('sentry-environment'),
            release: meta('sentry-release') || undefined,
            attachProps: false,
            dataCollection: {
                userInfo: false,
                cookies: false,
                httpHeaders: false,
                httpBodies: [],
                urlQueryParams: false,
                databaseQueryData: false,
                queues: false,
                stackFrameVariables: false,
                frameContextLines: 0,
            },
            maxBreadcrumbs: 0,
            tracesSampleRate: 0,
            replaysSessionSampleRate: 0,
            replaysOnErrorSampleRate: 0,
            integrations: (defaults) =>
                defaults.filter(
                    (integration) =>
                        !['Breadcrumbs', 'BrowserSession'].includes(
                            integration.name,
                        ),
                ),
            beforeSend: (event, hint) =>
                scrubBrowserEvent(
                    event,
                    window.location.pathname,
                    hint.originalException,
                ),
        });
    } catch {
        // A broken monitoring configuration must not prevent the application mounting.
        console.warn('Error monitoring could not be initialized.');
    }
}
