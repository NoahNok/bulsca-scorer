<?php

namespace App\Http\Middleware;

use App\DigitalJudge\DigitalJudge;
use App\Helpers\RouteHelpers;
use App\Models\Competition;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $shared = [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user()
            ],
            'env_local' => app()->environment('local'),
            // the policies are Blade pages on the main domain, so these are full urls to it
            'legal' => [
                'terms' => route('legal.terms'),
                'privacy' => route('legal.privacy'),
                'cookies' => route('legal.cookies'),
                'tradingAs' => config('legal.trading_as'),
                'contactEmail' => config('legal.contact_email'),
            ],
        ];

        // The live pages are public, so nothing about whoever is signed in (a TV left signed in at the pool
        // would show it in the page source): just the legal links and the main site's urls
        if ($this->isLive($request)) {
            return [
                ...collect($shared)->except(['auth', 'errors'])->all(),
                'live' => [
                    'site' => [
                        'home' => RouteHelpers::mainRoute('home'),
                        'explore' => RouteHelpers::mainRoute('explore'),
                    ],
                ],
            ];
        }

        if ($this->isManagementApp($request)) {
            return [
                ...$shared,
                // always sent, so a partial reload (picking a Pool) brings an empty flash rather than keeping the
                // last save's, which the layout would toast again
                'manage' => Inertia::always([
                    'isAdmin' => (bool) $request->user()?->isAdmin(),
                    // a Basic account can't use Management, so the header leaves its links out
                    'isBasic' => (bool) $request->user()?->isJudgeOnly(),
                    // the public site is on the main domain, and route() would build these on app.
                    'site' => [
                        'home' => RouteHelpers::mainRoute('home'),
                        'explore' => RouteHelpers::mainRoute('explore'),
                    ],
                    // the Blade pages' flashes (password reset status, invite errors), shown as alerts, and
                    // success, shown as a toast after a save
                    'flash' => [
                        'status' => $request->session()->get('status'),
                        'error' => $request->session()->get('alert-error'),
                        'success' => $request->session()->get('success'),
                    ],
                ]),
            ];
        }

        $competition = $request->route('competition');

        return [
            ...$shared,
            'judge' => [
                'isHeadRef' => $competition instanceof Competition ? DigitalJudge::isClientHeadJudge($competition) : false
            ],
        ];
    }

    public function handle(Request $request, Closure $next)
    {
        // The SSR renderer (the Vite plugin's dev endpoint) only knows the Digital Judge entry, app.ts,
        // which leaves out the Management pages, so the Management app renders client-side only
        Inertia::disableSsr(fn () => $this->isManagementApp(request()) || ! config('inertia.ssr.enabled', true));

        return parent::handle($request, $next);
    }

    /**
     * The Management app (Management and Admin pages, and the live pages, resources/js/manage.ts) has its own
     * root view and shared props, separate from the Digital Judge. See docs/adr/0002-public-blade-management-svelte.md.
     */
    public function rootView(Request $request): string
    {
        return $this->isManagementApp($request) ? 'manage' : $this->rootView;
    }

    /** Management and Admin on app., and the live pages on live., which the Management app also serves */
    private function isManagementApp(Request $request): bool
    {
        return $request->getHost() === RouteHelpers::domainRemap('app.') || $this->isLive($request);
    }

    private function isLive(Request $request): bool
    {
        return $request->getHost() === RouteHelpers::domainRemap('live.');
    }
}
