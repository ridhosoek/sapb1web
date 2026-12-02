<?php

namespace App\Integration\Sap;

use App\Integration\Sap\Exceptions\SapSessionUnavailableException;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Holds one Service Layer session per company database and purpose, shared by every process through the cache.
 *
 * A session is reused until it reaches its maximum age or SAP answers 401; a session that is replaced while still
 * valid is logged out. After a failed login every process waits before logging in again, with a delay that grows on
 * each consecutive failure, so an unhealthy Service Layer is not flooded with logins.
 */
class SapSessionManager
{
    public function __construct(private readonly SapCompanyContext $companies) {}

    /** @return array{session_id: string, route_id: string|null} */
    public function session(): array
    {
        return $this->sessionFor('transaction');
    }

    /** @return array{session_id: string, route_id: string|null} */
    public function serialViewSession(): array
    {
        return $this->sessionFor('serial_view');
    }

    /**
     * Drops the cached session after SAP refused it. Pass $logout when the session may still be alive in SAP.
     */
    public function forget(bool $logout = false): void
    {
        $this->forgetFor('transaction', $logout);
    }

    public function forgetSerialView(bool $logout = false): void
    {
        $this->forgetFor('serial_view', $logout);
    }

    /** @return array{session_id: string, route_id: string|null} */
    private function sessionFor(string $purpose): array
    {
        $companyDb = $this->companies->current();
        $cacheKey = $this->key('cache_key', $purpose, $companyDb);
        $cached = $this->cache()->get($cacheKey);

        if ($this->usable($cached)) {
            return $this->publicSession($cached);
        }

        $this->ensureLoginAllowed($purpose, $companyDb);

        try {
            return $this->cache()
                ->lock($this->key('lock_key', $purpose, $companyDb), $this->loginLockSeconds())
                ->block(10, function () use ($cacheKey, $companyDb, $purpose): array {
                    $cached = $this->cache()->get($cacheKey);

                    if ($this->usable($cached)) {
                        return $this->publicSession($cached);
                    }

                    // Another process may have failed while this one waited for the lock.
                    $this->ensureLoginAllowed($purpose, $companyDb);

                    try {
                        $session = $this->login($companyDb, $purpose);
                    } catch (Throwable $exception) {
                        $retryAt = $this->recordLoginFailure($purpose, $companyDb);

                        throw new SapSessionUnavailableException(
                            'Login ke SAP Service Layer gagal; login berikutnya ditahan sampai '.date('H:i:s', $retryAt)
                                .'. Permintaan ini belum dikirim ke SAP. Detail: '.$exception->getMessage(),
                            previous: $exception,
                        );
                    }

                    $this->cache()->forget($this->key('failure_key', $purpose, $companyDb));
                    $this->cache()->put(
                        $cacheKey,
                        [...$session, 'expires_at' => now()->addSeconds($this->maximumAgeSeconds())->getTimestamp()],
                        $this->maximumAgeSeconds() + $this->expiredSessionGraceSeconds(),
                    );

                    if ($this->valid($cached)) {
                        // The previous session reached its maximum age and may still be alive in SAP.
                        $this->logout($cached);
                    }

                    return $this->publicSession($session);
                });
        } catch (LockTimeoutException $exception) {
            throw new SapSessionUnavailableException(
                'Login ke SAP Service Layer sedang dijalankan proses lain dan belum selesai. Permintaan ini belum dikirim ke SAP; coba lagi sebentar lagi.',
                previous: $exception,
            );
        }
    }

    private function forgetFor(string $purpose, bool $logout): void
    {
        $cacheKey = $this->key('cache_key', $purpose, $this->companies->current());
        $cached = $this->cache()->get($cacheKey);
        $this->cache()->forget($cacheKey);

        if ($logout && $this->valid($cached)) {
            $this->logout($cached);
        }
    }

    /** @return array{session_id: string, route_id: string|null} */
    private function login(string $companyDb, string $purpose): array
    {
        if ($purpose === 'serial_view') {
            $companyCredentials = config("sap.goods_issue.serial_selection.view_credentials_by_company.{$companyDb}", []);
            $username = $companyCredentials['username'] ?? config('sap.goods_issue.serial_selection.view_username');
            $password = $companyCredentials['password'] ?? config('sap.goods_issue.serial_selection.view_password');

            if (! filled($username) || ! filled($password)) {
                throw new RuntimeException('SAP serial view credentials are not configured for this company database.');
            }
        } else {
            $companyCredentials = config("sap.company_credentials.{$companyDb}", []);
            $username = is_array($companyCredentials) && filled($companyCredentials['username'] ?? null)
                ? $companyCredentials['username']
                : config('sap.username');
            $password = is_array($companyCredentials) && filled($companyCredentials['password'] ?? null)
                ? $companyCredentials['password']
                : config('sap.password');
        }
        $response = $this->request()->post(ltrim(config('sap.endpoints.login'), '/'), [
            'CompanyDB' => $companyDb,
            'UserName' => $username,
            'Password' => $password,
        ]);

        if ($response->failed()) {
            $sapCode = data_get($response->json(), 'error.code');
            $sapMessage = data_get($response->json(), 'error.message.value');

            throw new RuntimeException(trim(sprintf(
                'Unable to authenticate to SAP Service Layer (HTTP %d%s). %s',
                $response->status(),
                is_scalar($sapCode) ? ', SAP '.$sapCode : '',
                is_string($sapMessage) ? $sapMessage : '',
            )));
        }

        $sessionId = $response->json('SessionId');

        if (! is_string($sessionId) || $sessionId === '') {
            throw new RuntimeException('SAP Service Layer login response did not include SessionId.');
        }

        return [
            'session_id' => $sessionId,
            'route_id' => $this->cookieValue($response->header('Set-Cookie'), 'ROUTEID'),
        ];
    }

    /**
     * Ends a session in SAP so that it does not stay open until the Service Layer timeout. Best effort: a failure is
     * logged and never replaces the caller's result.
     *
     * @param  array<string, mixed>  $session
     */
    private function logout(array $session): void
    {
        $cookies = 'B1SESSION='.$session['session_id'];

        if (filled($session['route_id'] ?? null)) {
            $cookies .= '; ROUTEID='.$session['route_id'];
        }

        try {
            $this->request()
                ->timeout(min(10, (int) config('sap.timeout_seconds')))
                ->withHeaders(['Cookie' => $cookies])
                ->post(ltrim(config('sap.endpoints.logout', '/Logout'), '/'));
        } catch (Throwable $exception) {
            Log::info('SAP Service Layer logout of a replaced session failed.', [
                'company_db' => $this->companies->current(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function ensureLoginAllowed(string $purpose, string $companyDb): void
    {
        $failure = $this->cache()->get($this->key('failure_key', $purpose, $companyDb));
        $retryAt = is_array($failure) ? (int) ($failure['retry_at'] ?? 0) : 0;

        if ($retryAt > now()->getTimestamp()) {
            throw new SapSessionUnavailableException(sprintf(
                'Login ke SAP Service Layer ditahan sampai %s setelah %d kali gagal berturut-turut. Permintaan ini belum dikirim ke SAP.',
                date('H:i:s', $retryAt),
                (int) ($failure['failures'] ?? 1),
            ));
        }
    }

    /** Records a failed login and returns the time before which no process may log in again. */
    private function recordLoginFailure(string $purpose, string $companyDb): int
    {
        $failureKey = $this->key('failure_key', $purpose, $companyDb);
        $previous = $this->cache()->get($failureKey);
        $failures = (is_array($previous) ? (int) ($previous['failures'] ?? 0) : 0) + 1;
        $baseDelay = max(1, (int) config('sap.session.login_backoff_seconds', 60));
        $maximumDelay = max($baseDelay, (int) config('sap.session.login_backoff_max_seconds', 600));
        $delay = min($baseDelay * (2 ** min($failures - 1, 10)), $maximumDelay);
        $retryAt = now()->addSeconds($delay)->getTimestamp();

        $this->cache()->put($failureKey, ['failures' => $failures, 'retry_at' => $retryAt], $maximumDelay + 3600);
        Log::warning('SAP Service Layer login failed; further logins are held back.', [
            'company_db' => $companyDb,
            'purpose' => $purpose,
            'consecutive_failures' => $failures,
            'retry_after_seconds' => $delay,
        ]);

        return $retryAt;
    }

    private function request(): PendingRequest
    {
        $baseUrl = config('sap.base_url');

        if (! is_string($baseUrl) || $baseUrl === '') {
            throw new RuntimeException('SAP Service Layer URL is not configured.');
        }

        $request = Http::baseUrl(rtrim($baseUrl, '/'))
            ->acceptJson()
            ->connectTimeout(config('sap.connect_timeout_seconds'))
            ->timeout(config('sap.timeout_seconds'));

        return config('sap.verify_tls') ? $request : $request->withoutVerifying();
    }

    private function cache(): Repository
    {
        return Cache::store(config('sap.session.cache_store'));
    }

    /** A login can take the connect timeout plus the request timeout; the lock must outlive it. */
    private function loginLockSeconds(): int
    {
        return (int) config('sap.connect_timeout_seconds') + (int) config('sap.timeout_seconds') + 15;
    }

    private function maximumAgeSeconds(): int
    {
        return max(60, (int) config('sap.session.ttl_seconds'));
    }

    /** How long an expired session stays readable so that it can be logged out when it is replaced. */
    private function expiredSessionGraceSeconds(): int
    {
        return 1800;
    }

    private function valid(mixed $session): bool
    {
        return is_array($session) && is_string($session['session_id'] ?? null) && $session['session_id'] !== '';
    }

    private function usable(mixed $session): bool
    {
        if (! $this->valid($session)) {
            return false;
        }

        // Sessions cached before the maximum age was stored expire with their cache entry.
        return ! isset($session['expires_at']) || (int) $session['expires_at'] > now()->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array{session_id: string, route_id: string|null}
     */
    private function publicSession(array $session): array
    {
        return [
            'session_id' => $session['session_id'],
            'route_id' => is_string($session['route_id'] ?? null) ? $session['route_id'] : null,
        ];
    }

    private function key(string $configKey, string $purpose, string $companyDb): string
    {
        $baseKey = config("sap.session.{$configKey}", "sap:service-layer:{$configKey}");
        $suffix = $purpose === 'transaction' ? '' : ':'.$purpose;

        return $baseKey.$suffix.':'.hash('sha256', $companyDb);
    }

    private function cookieValue(?string $header, string $name): ?string
    {
        if (! $header || ! preg_match('/(?:^|[,;]\s*)'.preg_quote($name, '/').'=([^;,]+)/', $header, $matches)) {
            return null;
        }

        return $matches[1];
    }
}
