<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Integration\Sap\SapCompanyContext;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(SapCompanyContext $companies): View
    {
        return view('auth.login', ['sapCompanies' => $companies->available()]);
    }

    public function store(Request $request, SapCompanyContext $companies): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'sap_company_db' => ['required', 'string', Rule::in($companies->available())],
        ]);
        $credentials = [
            'email' => $validated['email'],
            'password' => $validated['password'],
        ];
        $key = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan login. Coba kembali dalam '.RateLimiter::availableIn($key).' detik.',
            ]);
        }

        if (! Auth::attempt([...$credentials, 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            AuditLog::query()->create([
                'event' => 'auth.login_failed',
                'metadata' => [
                    'company_db' => $validated['sap_company_db'],
                    'email_fingerprint' => hash_hmac('sha256', Str::lower(trim($validated['email'])), (string) config('app.key')),
                ],
                'ip_address' => $request->ip(),
            ]);
            throw ValidationException::withMessages(['email' => 'Email atau password tidak sesuai.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put('sap_company_db', $validated['sap_company_db']);
        AuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'event' => 'auth.logged_in',
            'auditable_type' => User::class,
            'auditable_id' => $request->user()->id,
            'metadata' => ['company_db' => $validated['sap_company_db']],
            'ip_address' => $request->ip(),
        ]);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        AuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'event' => 'auth.logged_out',
            'auditable_type' => User::class,
            'auditable_id' => $request->user()->id,
            'metadata' => ['company_db' => $request->session()->get('sap_company_db')],
            'ip_address' => $request->ip(),
        ]);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
