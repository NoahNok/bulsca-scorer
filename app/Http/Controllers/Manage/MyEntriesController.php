<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Helpers\RouteHelpers;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My entries (Svelte): the Online entries of whoever's signed in, and a Basic account's home on app.
 */
class MyEntriesController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Manage/MyEntries', [
            'judgeUrl' => RouteHelpers::externalRoute('judge', 'judge.index'),
        ]);
    }
}
