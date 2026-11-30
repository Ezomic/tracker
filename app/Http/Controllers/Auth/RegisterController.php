<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\RegisterInvitedUserAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreRegistrationRequest;
use App\Mail\LoginCodeMail;
use App\Services\OneTimeCodeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function __construct(private readonly OneTimeCodeService $codes) {}

    public function create(Request $request): Response
    {
        return Inertia::render('auth/Register', [
            // Prefilled when arriving from a project invitation link.
            'email' => $request->query('email'),
        ]);
    }

    public function store(StoreRegistrationRequest $request, RegisterInvitedUserAction $register): RedirectResponse
    {
        $email = Str::lower($request->string('email')->toString());

        // Enumeration-safe: invited, registered and unknown addresses all land
        // on the verify screen, so the response never says which one this was.
        if ($register->handle($request->string('name')->toString(), $email) === null) {
            $this->codes->issueUnmatchable("login-code:{$email}");
        } else {
            $code = $this->codes->issue("login-code:{$email}");

            Mail::to($email)->send(new LoginCodeMail($code));
        }

        $request->session()->put('login-code-email', $email);

        return to_route('login.code.verify');
    }
}
