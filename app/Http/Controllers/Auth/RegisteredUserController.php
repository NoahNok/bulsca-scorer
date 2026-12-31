<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Concerns\RegistersAccounts;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sign up on app. (Svelte). Anyone can make a Basic account, to enter competitions and use the Digital
 * Judge. A Full account, which can use Management, comes from an Invite (AccountInviteController).
 */
class RegisteredUserController extends Controller
{
    use RegistersAccounts;

    public function create(): Response
    {
        return Inertia::render('Manage/Auth/Register');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->startRegistration($request);

        if (is_string($user)) {
            return back()->withErrors(['email' => $user]);
        }

        // they finish signing up by entering the PIN
        $request->session()->put(ConfirmEmailController::SESSION_KEY, $user->id);

        return redirect()->route('confirm-email');
    }
}
