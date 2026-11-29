<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\CodeVerification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreLoginCodeRequest;
use App\Http\Requests\Auth\VerifyLoginCodeRequest;
use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Services\OneTimeCodeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class EmailLoginCodeController extends Controller
{
    public function __construct(private readonly OneTimeCodeService $codes) {}

    public function create(): Response
    {
        return Inertia::render('auth/EmailCode');
    }

    public function store(StoreLoginCodeRequest $request): RedirectResponse
    {
        $email = Str::lower($request->string('email')->toString());

        // Service accounts are skipped silently, exactly like an unknown
        // address: the response must not reveal which of the two it was.
        if (User::query()->where('email', $email)->where('is_service', false)->exists()) {
            $code = $this->codes->issue($this->cacheKey($email));

            Mail::to($email)->send(new LoginCodeMail($code));
        } else {
            $this->codes->issueUnmatchable($this->cacheKey($email));
        }

        $request->session()->put('login-code-email', $email);

        return to_route('login.code.verify');
    }

    public function verify(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has('login-code-email')) {
            return to_route('login.code.create');
        }

        return Inertia::render('auth/EmailCodeVerify', [
            'email' => $request->session()->get('login-code-email'),
        ]);
    }

    public function authenticate(VerifyLoginCodeRequest $request): RedirectResponse
    {
        $email = $request->session()->get('login-code-email');

        if (! is_string($email)) {
            return to_route('login.code.create');
        }

        $result = $this->codes->verify($this->cacheKey($email), $request->string('code')->toString());

        if ($result === CodeVerification::Expired) {
            return back()->withErrors(['code' => 'This code has expired. Request a new one.']);
        }

        if ($result === CodeVerification::Incorrect) {
            return back()->withErrors(['code' => 'That code is incorrect.']);
        }

        $user = User::query()->where('email', $email)->first();

        // A valid code can outlive its user: the account may be deleted or its
        // email changed within the code's TTL. Fail gracefully rather than
        // letting firstOrFail render a bare 404.
        if ($user === null) {
            $request->session()->forget('login-code-email');

            return to_route('login.code.create')
                ->withErrors(['email' => 'That account is no longer available. Please start again.']);
        }

        // A verified code proves ownership of the address, so confirm the email
        // on first use — new registrants start unverified.
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $request->session()->forget('login-code-email');

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function cacheKey(string $email): string
    {
        return "login-code:{$email}";
    }
}
