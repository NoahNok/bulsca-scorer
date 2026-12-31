<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;

/**
 * Making your own account, which is always a Basic one (`judge_only`), in the Digital Judge or on app.
 *
 * The name and password are only saved once the session that chose them enters the PIN, which proves they
 * own the email. Saving them sooner would let anyone set the password on someone else's account.
 */
trait RegistersAccounts
{
    use SendsLoginPins;

    /**
     * Check the sign up form and email a PIN. Returns the account it's for, or an error message when
     * too many PINs have been sent.
     */
    private function startRegistration(Request $request): User|string
    {
        // an account an Organiser made for this email (by adding them as an Official) can be claimed until
        // it's verified
        $user = User::where('email', $request->input('email'))
            ->where('judge_only', true)
            ->whereNull('email_verified_at')
            ->first();

        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user)],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        if ($error = $this->throttlePinSend($request, $validated['email'])) {
            return $error;
        }

        if (!$user) {
            // a random password until the PIN is entered
            $user = new User();
            $user->name = $validated['name'];
            $user->email = $validated['email'];
            $user->password = Hash::make(Str::random(40));
            $user->judge_only = true;
            $user->save();
        }

        $request->session()->put(self::pendingRegistrationKey(), [
            'user_id'  => $user->id,
            'name'     => $validated['name'],
            'password' => Hash::make($validated['password']),
        ]);

        $user->sendOneTimePassword();

        return $user;
    }

    /**
     * Whoever's just entered the PIN owns the email, so verify it and save the name and password from a
     * registration made in this session.
     */
    private function completeRegistration(Request $request, User $user): void
    {
        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        $pending = $request->session()->pull(self::pendingRegistrationKey());

        if (!$pending || $pending['user_id'] !== $user->id) {
            return;
        }

        $user->name = $pending['name'];
        $user->password = $pending['password'];
        $user->save();
    }

    private static function pendingRegistrationKey(): string
    {
        return 'judge_pending_registration';
    }
}
