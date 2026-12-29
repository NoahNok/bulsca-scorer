<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Concerns\RegistersAccounts;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entering the emailed PIN on app. (Svelte): the last step of signing up, and of signing in to a Basic
 * account whose email was never confirmed. Who it's for is kept in the session, by whichever sent them here.
 */
class ConfirmEmailController extends Controller
{
    use RegistersAccounts;

    public const SESSION_KEY = 'confirm_email_user';

    public function show(Request $request): Response|\Inertia\Response
    {
        $user = $this->user($request);

        if (!$user) {
            return redirect()->route('login');
        }

        return Inertia::render('Manage/Auth/ConfirmEmail', ['email' => $user->email]);
    }

    public function store(Request $request): Response
    {
        $user = $this->user($request);

        if (!$user) {
            return redirect()->route('login');
        }

        $request->validate(['pin' => ['required', 'digits:6']], [
            'pin.required' => 'Enter the PIN from the email.',
            'pin.digits' => 'The PIN is 6 digits.',
        ]);

        // attempts are rate limited per user by the one-time-passwords package
        $result = $user->attemptLoginUsingOneTimePassword($request->input('pin'), remember: true);

        if (!$result->isOk()) {
            return back()->withErrors(['pin' => $this->pinErrorMessage($result)]);
        }

        $this->completeRegistration($request, $user);
        $request->session()->forget(self::SESSION_KEY);
        $request->session()->regenerate();

        // a full visit, back to the page that asked them to sign in
        return Inertia::location(redirect()->intended(RouteServiceProvider::HOME)->getTargetUrl());
    }

    public function resend(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        if (!$user) {
            return redirect()->route('login');
        }

        if ($error = $this->throttlePinSend($request, $user->email)) {
            return back()->withErrors(['pin' => $error]);
        }

        $user->sendOneTimePassword();

        return back()->with('status', "We've sent a new PIN.");
    }

    private function user(Request $request): ?User
    {
        return User::find($request->session()->get(self::SESSION_KEY));
    }
}
