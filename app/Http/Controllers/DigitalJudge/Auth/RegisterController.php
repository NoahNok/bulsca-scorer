<?php

namespace App\Http\Controllers\DigitalJudge\Auth;

use App\Http\Controllers\Concerns\RegistersAccounts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;

class RegisterController extends Controller
{
    use RegistersAccounts;

    public function register()
    {
        return Inertia::render("Judge/Auth/Register");
    }

    public function registerPost(Request $request)
    {
        $judge = $this->startRegistration($request);

        if (is_string($judge)) {
            return back()->withErrors(['email' => $judge])->withInput();
        }

        // they finish signing up by entering the PIN on the login page
        return Inertia::render("Judge/Auth/Login", [
            'stage'      => 'pin',
            'email'      => $judge->email,
            'registered' => true,
        ]);
    }
}
