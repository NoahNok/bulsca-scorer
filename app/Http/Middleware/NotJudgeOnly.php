<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NotJudgeOnly
{
    /**
     * Keep Basic accounts (judge_only) out of Management, sending them to My entries, their home on app.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->isJudgeOnly()) {
            return $next($request);
        }

        $redirect = redirect()->route('manage.my_entries.index');

        // the home is where signing in leads, so only say why when they asked for something else
        return $request->routeIs('manage.home')
            ? $redirect
            : $redirect->with('alert-error', "Your account can't open Management. Ask an Organiser to invite you.");
    }
}
