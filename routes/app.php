<?php

use App\Helpers\RouteHelpers;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountInviteController;
use App\Http\Controllers\Manage\ChampionshipController;
use App\Http\Controllers\CompetitionController;
use App\Http\Controllers\DigitalJudge\DigitalJudgeController;
use App\Http\Controllers\LeagueController;
use App\Http\Controllers\Manage\CompetitionActivityController;
use App\Http\Controllers\Manage\Admin\AdminActivityController;
use App\Http\Controllers\Manage\Admin\AdminCompetitionsController;
use App\Http\Controllers\Manage\Admin\AdminMarkingPointTemplatesController;
use App\Http\Controllers\Manage\Admin\AdminUsersController;
use App\Http\Controllers\Manage\CompetitionCreateController;
use App\Http\Controllers\Manage\CompetitionDashboardController;
use App\Http\Controllers\Manage\CompetitionEntriesController;
use App\Http\Controllers\Manage\CompetitionEventsController;
use App\Http\Controllers\Manage\CompetitionOfficialsController;
use App\Http\Controllers\Manage\EntryFormController;
use App\Http\Controllers\Manage\EntryFormTemplatesController;
use App\Http\Controllers\Manage\EntryPeopleController;
use App\Http\Controllers\Manage\EntryQuestionsController;
use App\Http\Controllers\Manage\FinanceController;
use App\Http\Controllers\Manage\EntryRemindersController;
use App\Http\Controllers\Manage\HeatsAndDrawsController;
use App\Http\Controllers\Manage\HeatsController;
use App\Http\Controllers\Manage\DrawsController;
use App\Http\Controllers\Manage\MasterSheetsController;
use App\Http\Controllers\Manage\ResultSheetsController;
use App\Http\Controllers\Manage\SercEventController;
use App\Http\Controllers\Manage\SpeedEventController;
use App\Http\Controllers\Manage\ManageController;
use App\Http\Controllers\Manage\MyEntriesController;
use App\Http\Controllers\Manage\OnlineEntriesController;
use App\Http\Controllers\Manage\OrganisationController as ManageOrganisationController;
use App\Http\Controllers\Manage\OrganisationAccountsController;
use App\Http\Controllers\Manage\OrganisationCreateController;
use App\Http\Controllers\Manage\OrganisationOfficialsController;
use App\Http\Controllers\Manage\OrganisationScoringController;
use App\Http\Controllers\Manage\ViolationCodesController;
use App\Http\Controllers\PrintableController;
use App\Http\Controllers\ResultsPrintoutController;
use App\Http\Controllers\SERCController;
use App\Http\Middleware\CompetitionOwnsRouteModels;
use App\Http\Middleware\RecordCompetitionVisit;
use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\SERC;
use Illuminate\Support\Facades\Route;

/*
| The app. subdomain: every signed-in page (Management, Admin, account, sign in), like the
| Digital Judge on judge. The main domain is public only, and sends old links here (web.php).
|
| Pages are Blade until each is redesigned into the Management app (Svelte, resources/js/manage.ts).
| HandleInertiaRequests gives every Inertia page on this domain the Management root view and
| shared props. Name new routes manage.* (Admin pages manage.admin.*).
| See docs/adr/0002-public-blade-management-svelte.md.
*/

Route::domain(RouteHelpers::domainRemap("app."))->group(function () {
    require __DIR__ . '/auth.php';

    // Turning reminder emails off, from the link in one: the signature stands in for signing in
    Route::middleware('signed:relative')->group(function () {
        Route::get('/entry-reminders/{entry}/{user}', [EntryRemindersController::class, 'show'])->name('manage.entry_reminders');
        Route::post('/entry-reminders/{entry}/{user}', [EntryRemindersController::class, 'update'])->name('manage.entry_reminders.update');
    });

    // Every account, Basic ones included: entering competitions, and their own account
    Route::middleware('auth')->group(function () {
        Route::prefix('my-entries')->name('manage.my_entries.')->group(function () {
            Route::get('', [MyEntriesController::class, 'index'])->name('index');
            // the public page's Enter button
            Route::get('/start/{comp}', [MyEntriesController::class, 'start'])->name('start');
            Route::post('/start/{comp}', [MyEntriesController::class, 'store'])->name('store');

            // helping with someone else's, from the link in the invite's email
            Route::prefix('/invites/{invite}')->name('invites.')->group(function () {
                $gone = fn () => EntryPeopleController::noLongerValid();
                Route::get('', [EntryPeopleController::class, 'show'])->name('show')->missing($gone);
                Route::post('/accept', [EntryPeopleController::class, 'accept'])->name('accept')->missing($gone);
                Route::post('/decline', [EntryPeopleController::class, 'decline'])->name('decline')->missing($gone);
            });

            Route::prefix('/{entry}')->group(function () {
                Route::get('', [MyEntriesController::class, 'show'])->name('show');
                // it emails whoever they type, so not many
                Route::post('/people', [EntryPeopleController::class, 'invite'])->name('people.invite')->middleware('throttle:20,60');
                Route::delete('/people/{user}', [EntryPeopleController::class, 'remove'])->name('people.remove');
                Route::post('/people/{user}/hand-over', [EntryPeopleController::class, 'handOver'])->name('people.hand_over');
                Route::delete('/people/invites/{invite}', [EntryPeopleController::class, 'cancelInvite'])->name('people.cancel_invite');
                Route::put('', [MyEntriesController::class, 'update'])->name('update');
                Route::post('/read-list', [MyEntriesController::class, 'readList'])->name('read_list')->middleware('throttle:60,1');
                Route::post('/send', [MyEntriesController::class, 'send'])->name('send')->middleware('throttle:20,10');
                Route::post('/withdraw', [MyEntriesController::class, 'withdraw'])->name('withdraw');
                Route::post('/revert', [MyEntriesController::class, 'revert'])->name('revert');
                Route::post('/remove-names', [MyEntriesController::class, 'removeNames'])->name('remove_names');
                Route::delete('', [MyEntriesController::class, 'destroy'])->name('destroy');
            });
        });

        Route::prefix('account')->group(function () {
            Route::get('', [AccountController::class, 'edit'])->name('account');
            Route::post('', [AccountController::class, 'update'])->name('account.update');
            Route::put('password', [AccountController::class, 'updatePassword'])->name('account.password.update');
            Route::delete('devices/{login}', [AccountController::class, 'signOutDevice'])->whereNumber('login')->name('account.devices.destroy');
            Route::delete('devices', [AccountController::class, 'signOutOtherDevices'])->name('account.devices.destroy-others');
        });
    });

    Route::middleware(['auth', 'not.judge-only'])->group(function () {
        // The Management app's home (Svelte). Guests are sent to sign in by the auth middleware
        Route::get('/', [ManageController::class, 'home'])->name('manage.home');
        Route::redirect('/v2', '/');
        Route::permanentRedirect('/dashboard', '/');
    });

    Route::middleware(['auth', 'not.judge-only'])->group(function () {

        Route::redirect('/comps', '/')->name('comps');

        Route::get('/create', [CompetitionCreateController::class, 'create'])->name('manage.competitions.create');
        Route::post('/create', [CompetitionCreateController::class, 'store'])->name('manage.competitions.store');

        Route::prefix('/comps/{comp}')->middleware([CompetitionOwnsRouteModels::class, RecordCompetitionVisit::class])->group(function () {
            Route::get('', [CompetitionDashboardController::class, 'overview'])->middleware('can:access,comp,"view"')->name('comps.view');

            Route::get('/activity-log', [CompetitionActivityController::class, 'show'])->middleware('can:access,comp,"admin"')->name('manage.competitions.activity');

            Route::middleware('can:access,comp,"admin"')->group(function () {
                Route::post('/digital-judge-toggle', [DigitalJudgeController::class, 'toggle'])->name('dj.toggle');

                Route::post('/digital-judge-settings', [DigitalJudgeController::class, 'settingsPost'])->name('dj.settings');
                Route::post('/digital-judge-sercs-release', [DigitalJudgeController::class, 'sercsReleasePost'])->name('dj.sercs-release');
                Route::get('/digital-judge-qrs', [DigitalJudgeController::class, 'qrs'])->name('dj.qrs');


                Route::get('/create-stats', [CompetitionController::class, 'createCompetitionStats'])->name('comps.createStats');


                Route::get('/settings', [CompetitionDashboardController::class, 'settings'])->name('manage.competitions.settings');
                Route::post('/settings', [CompetitionController::class, 'updateCompetitionSettings'])->name('comps.settings');
                Route::post('/settings/scoring', [CompetitionController::class, 'updateCompetitionScoringSettings'])->name('comps.settings.scoring');
                Route::post('/delete', [CompetitionController::class, 'deleteComp'])->name('comps.delete');


                Route::post('/account/{account}', [CompetitionController::class, 'editCompetitionAccount'])->name('comps.accounts.edit');
                Route::delete('/account/{account}', [CompetitionController::class, 'deleteCompetitionAccount'])->name('comps.accounts.delete');
                Route::post('/accounts/invitee', [CompetitionController::class, 'inviteCompetitionAccount'])->name('comps.accounts.invite');
                Route::delete('/invites/{invite}', [CompetitionController::class, 'cancelCompetitionInvite'])->name('comps.accounts.invites.destroy');
                Route::post('/account/serc-writer/new-password', [CompetitionController::class, 'resetSercWriterAccountPassword'])->name('comps.accounts.serc-writer.new-password');

                Route::get('/officials', [CompetitionOfficialsController::class, 'index'])->name('manage.competitions.officials');
                Route::post('/officials', [CompetitionOfficialsController::class, 'store'])->name('manage.competitions.officials.store');
                Route::get('/officials/search', [CompetitionOfficialsController::class, 'search'])->name('manage.competitions.officials.search');
                Route::post('/officials/copy', [CompetitionOfficialsController::class, 'copy'])->name('manage.competitions.officials.copy');
                Route::post('/officials/{official}/resend', [CompetitionOfficialsController::class, 'resend'])->whereNumber('official')->name('manage.competitions.officials.resend');
                Route::post('/officials/{official}', [CompetitionOfficialsController::class, 'update'])->whereNumber('official')->name('manage.competitions.officials.update');
                Route::delete('/officials/{official}', [CompetitionOfficialsController::class, 'destroy'])->whereNumber('official')->name('manage.competitions.officials.destroy');
            });

            // ENTRY FORM: how people enter online, set up by Organisers
            Route::middleware('can:access,comp,"admin"')->group(function () {
                Route::get('/entry-form', [EntryFormController::class, 'edit'])->name('manage.competitions.entry_form');
                Route::get('/entry-form/preview', [EntryFormController::class, 'preview'])->name('manage.competitions.entry_form.preview');
                Route::post('/entry-form', [EntryFormController::class, 'update'])->name('manage.competitions.entry_form.update');
                Route::post('/entry-form/save-template', [EntryFormTemplatesController::class, 'store'])->name('manage.competitions.entry_form.save_template');
                Route::post('/entry-form/from-template', [EntryFormTemplatesController::class, 'apply'])->name('manage.competitions.entry_form.from_template');

                Route::prefix('/entry-form/questions')->group(function () {
                    Route::get('', [EntryQuestionsController::class, 'index'])->name('manage.competitions.entry_questions');
                    Route::post('', [EntryQuestionsController::class, 'store'])->name('manage.competitions.entry_questions.store');
                    Route::post('/order', [EntryQuestionsController::class, 'reorder'])->name('manage.competitions.entry_questions.reorder');
                    Route::post('/{question}', [EntryQuestionsController::class, 'update'])->whereNumber('question')->name('manage.competitions.entry_questions.update');
                    Route::delete('/{question}', [EntryQuestionsController::class, 'destroy'])->whereNumber('question')->name('manage.competitions.entry_questions.destroy');
                });
            });

            // ENTRIES & LEAGUES: one Svelte page, each entry and league saved on its own from a dialog
            Route::middleware('can:access,comp,"teams"')->group(function () {
                Route::get('/entries', [CompetitionEntriesController::class, 'index'])->name('manage.competitions.entries');
                Route::get('/entities', fn (Competition $comp) => redirect()->route('manage.competitions.entries', $comp, 301));

                Route::prefix('/entries')->name('manage.competitions.entries.')->group(function () {
                    Route::post('/clubs', [CompetitionEntriesController::class, 'storeClub'])->name('clubs.store');
                    Route::post('/clubs/{club}', [CompetitionEntriesController::class, 'updateClub'])->name('clubs.update');
                    Route::delete('/clubs/{club}', [CompetitionEntriesController::class, 'destroyClub'])->name('clubs.destroy');

                    Route::post('/teams', [CompetitionEntriesController::class, 'storeTeam'])->name('teams.store');
                    Route::post('/teams/{team}', [CompetitionEntriesController::class, 'updateTeam'])->name('teams.update');
                    Route::delete('/teams/{team}', [CompetitionEntriesController::class, 'destroyTeam'])->name('teams.destroy');

                    Route::post('/competitors', [CompetitionEntriesController::class, 'storeCompetitor'])->name('competitors.store');
                    Route::post('/competitors/{competitor}', [CompetitionEntriesController::class, 'updateCompetitor'])->name('competitors.update');
                    Route::delete('/competitors/{competitor}', [CompetitionEntriesController::class, 'destroyCompetitor'])->name('competitors.destroy');
                });

                // ONLINE ENTRIES: reviewing what people have sent through the Entry form
                Route::get('/online-entries', [OnlineEntriesController::class, 'index'])->name('manage.competitions.online_entries');
                Route::prefix('/online-entries')->name('manage.competitions.online_entries.')->group(function () {
                    Route::post('/accept-all', [OnlineEntriesController::class, 'acceptAll'])->name('accept_all');
                    Route::get('/order-totals', [OnlineEntriesController::class, 'orderTotals'])->name('order_totals');
                    Route::get('/order-totals.csv', [OnlineEntriesController::class, 'orderTotalsCsv'])->name('order_totals.csv');
                    Route::get('/people.csv', [OnlineEntriesController::class, 'peopleCsv'])->name('people.csv');
                    Route::get('/{entry}', [OnlineEntriesController::class, 'show'])->name('show');
                    Route::post('/{entry}/accept', [OnlineEntriesController::class, 'accept'])->name('accept');
                    Route::post('/{entry}/send-back', [OnlineEntriesController::class, 'sendBack'])->name('send_back');
                    Route::post('/{entry}/allow-changes', [OnlineEntriesController::class, 'allowChanges'])->name('allow_changes');
                    Route::post('/{entry}/stop-changes', [OnlineEntriesController::class, 'stopChanges'])->name('stop_changes');
                    Route::post('/{entry}/decline', [OnlineEntriesController::class, 'decline'])->name('decline');
                });

                Route::prefix('/leagues')->name('manage.competitions.leagues.')->group(function () {
                    Route::post('', [LeagueController::class, 'store'])->name('store');
                    Route::post('/{league}', [LeagueController::class, 'update'])->name('update');
                    Route::delete('/{league}', [LeagueController::class, 'delete'])->name('destroy');
                });
            });


            // FINANCE: what Online entries come to and what's been paid, for someone who may see nothing else
            Route::prefix('/finance')->middleware('can:access,comp,"finance"')->group(function () {
                Route::get('', [FinanceController::class, 'index'])->name('manage.competitions.finance');
                Route::name('manage.competitions.finance.')->group(function () {
                    Route::get('/payments.csv', [FinanceController::class, 'csv'])->name('csv');
                    Route::post('/remind', [FinanceController::class, 'remindAll'])->name('remind_all');
                    Route::get('/{entry}', [FinanceController::class, 'show'])->name('show');
                    Route::post('/{entry}/payments', [FinanceController::class, 'store'])->name('payments.store');
                    Route::post('/{entry}/refunds', [FinanceController::class, 'refund'])->name('refunds.store');
                    Route::post('/{entry}/payments/{payment}/reverse', [FinanceController::class, 'reverse'])->whereNumber('payment')->name('payments.reverse');
                    Route::post('/{entry}/remind', [FinanceController::class, 'remind'])->name('remind');
                });
            });

            // EVENTS
            Route::prefix('/events')->middleware('can:access,comp,"speed|serc|serc_writer"')->group(function () {

                Route::get('', [CompetitionEventsController::class, 'index'])->name('manage.competitions.events');

                // SPEEDS: one Svelte page per event, each part of it saved on its own
                Route::prefix('/speeds')->middleware('can:access,comp,"speed"')->group(function () {
                    Route::post('', [CompetitionEventsController::class, 'storeSpeed'])->name('manage.competitions.events.speeds.store');

                    Route::prefix('/{event}')->name('manage.competitions.events.speeds.')->group(function () {
                        Route::get('', [SpeedEventController::class, 'show'])->name('show');
                        Route::get('/results', [SpeedEventController::class, 'editResults'])->name('results.edit');
                        Route::get('/settings', [SpeedEventController::class, 'settings'])->name('settings');
                        Route::post('/results', [SpeedEventController::class, 'saveResults'])->name('results');
                        Route::post('/setup', [SpeedEventController::class, 'saveSetup'])->name('setup');
                        Route::post('/visibility', [SpeedEventController::class, 'visibility'])->name('visibility');
                        Route::post('/scoring', [SpeedEventController::class, 'saveScoring'])->name('scoring');
                        Route::delete('', [SpeedEventController::class, 'destroy'])->name('destroy');

                        // The old pages, now the results page and parts of the settings page
                        foreach (['edit' => ['settings', ''], 'edit-result' => ['results.edit', ''], 'scoring-settings' => ['settings', '#scoring']] as $old => [$page, $part]) {
                            Route::get("/$old", fn (Competition $comp, CompetitionSpeedEvent $event) => redirect(route("manage.competitions.events.speeds.$page", [$comp, $event]) . $part, 301))->name("old.$old");
                        }
                    });

                    Route::get('/{event}/print-results', [ResultsPrintoutController::class, 'speedEvent'])->name('comps.view.events.speeds.printResults');
                    Route::get('/{event}/digital-judge-toggle', [DigitalJudgeController::class, 'speedToggle'])->name('dj.speedToggle');
                });

                // SERCS: a Svelte page per SERC, with its setup, settings and marking on their own pages

                Route::prefix('/sercs')->middleware('can:access,comp,"serc|serc_writer"')->group(function () {
                    Route::get('/create', [SercEventController::class, 'create'])->name('manage.competitions.events.sercs.create');
                    Route::post('', [SercEventController::class, 'store'])->name('manage.competitions.events.sercs.store');
                    Route::get('/add', fn (Competition $comp) => redirect(route('manage.competitions.events.sercs.create', $comp), 301))->name('manage.competitions.events.sercs.old.add');

                    Route::prefix('/{serc}')->group(function () {
                        Route::name('manage.competitions.events.sercs.')->group(function () {
                            Route::get('', [SercEventController::class, 'show'])->name('show');
                            Route::get('/setup', [SercEventController::class, 'setup'])->name('setup');
                            Route::post('/setup', [SercEventController::class, 'saveSetup'])->name('setup.save');

                            Route::middleware('can:access,comp,"serc"')->group(function () {
                                Route::get('/settings', [SercEventController::class, 'settings'])->name('settings');
                                Route::post('/visibility', [SercEventController::class, 'visibility'])->name('visibility');
                                Route::post('/scoring', [SercEventController::class, 'saveScoring'])->name('scoring');
                                Route::delete('', [SercEventController::class, 'destroy'])->name('destroy');

                                Route::get('/results/{entity}', [SercEventController::class, 'marks'])->whereNumber('entity')->name('marks');
                                Route::post('/results/{entity}', [SercEventController::class, 'saveMarks'])->whereNumber('entity')->name('marks.save');
                                // Clearing every mark at once is for Organisers (and Admins) only
                                Route::delete('/results/{entity}', [SercEventController::class, 'clearMarks'])->whereNumber('entity')->middleware('can:access,comp,"admin"')->name('marks.clear');
                                Route::get('/mark-splits', [SercEventController::class, 'markSplits'])->name('mark-splits');
                                Route::get('/league-objectives', [SercEventController::class, 'leagueObjectives'])->name('league-objectives');

                                Route::get('/results/{entity}/edit', fn (Competition $comp, SERC $serc, int $entity) => redirect(route('manage.competitions.events.sercs.marks', [$comp, $serc, $entity]), 301))->whereNumber('entity')->name('old.marks');
                            });

                            // The old pages, now the setup page, a part of the settings page and League Objectives
                            foreach (['edit' => ['setup', ''], 'scoring-settings' => ['settings', '#scoring'], 'restriction-map' => ['league-objectives', '']] as $old => [$page, $part]) {
                                Route::get("/$old", fn (Competition $comp, SERC $serc) => redirect(route("manage.competitions.events.sercs.$page", [$comp, $serc]) . $part, 301))->name("old.$old");
                            }
                        });

                        Route::get('/print-results', [ResultsPrintoutController::class, 'serc'])->name('comps.view.events.sercs.printResults');

                        Route::middleware('can:access,comp,"serc"')->group(function () {
                            Route::get('/digital-judge-toggle', [DigitalJudgeController::class, 'sercToggle'])->name('dj.sercToggle');

                            Route::post('/image', [SERCController::class, 'addSercImage'])->name('comps.view.sercs.image');
                            Route::get('/image/remove', [SERCController::class, 'removeSercImage'])->name('comps.view.sercs.image.remove');
                        });
                    });
                });
            });


            // RESULTS: Svelte pages for the overview, each Results sheet and Master sheet, and their New/Edit
            // forms, and the sheets' Results printouts (PDFs).
            Route::prefix('/results')->middleware('can:access,comp,"results"')->group(function () {
                Route::name('manage.competitions.results')->group(function () {
                    Route::get('', [ResultSheetsController::class, 'index']);
                    Route::post('/publish', [ResultSheetsController::class, 'publish'])->name('.publish');
                    Route::post('/finalise', [ResultSheetsController::class, 'finalise'])->name('.finalise');

                    Route::get('/create', [ResultSheetsController::class, 'create'])->name('.create');
                    Route::post('', [ResultSheetsController::class, 'store'])->name('.store');
                    Route::prefix('/{sheet}')->whereNumber('sheet')->group(function () {
                        Route::get('', [ResultSheetsController::class, 'show'])->name('.show');
                        Route::get('/edit', [ResultSheetsController::class, 'edit'])->name('.edit');
                        Route::post('', [ResultSheetsController::class, 'update'])->name('.update');
                        Route::post('/visibility', [ResultSheetsController::class, 'visibility'])->name('.visibility');
                        Route::delete('', [ResultSheetsController::class, 'destroy'])->name('.destroy');
                        Route::get('/print/standings', [ResultsPrintoutController::class, 'standings'])->name('.print.standings');
                        Route::get('/print/breakdown', [ResultsPrintoutController::class, 'breakdown'])->name('.print.breakdown');
                    });
                });

                Route::prefix('/master')->name('manage.competitions.results.master.')->group(function () {
                    Route::get('/create', [MasterSheetsController::class, 'create'])->name('create');
                    Route::post('', [MasterSheetsController::class, 'store'])->name('store');
                    Route::get('/add', fn (Competition $comp) => redirect(route('manage.competitions.results.master.create', $comp), 301))->name('old.add');
                    Route::prefix('/{master}')->whereNumber('master')->group(function () {
                        Route::get('', [MasterSheetsController::class, 'show'])->name('show');
                        Route::get('/edit', [MasterSheetsController::class, 'edit'])->name('edit');
                        Route::post('', [MasterSheetsController::class, 'update'])->name('update');
                        Route::post('/visibility', [MasterSheetsController::class, 'visibility'])->name('visibility');
                        Route::delete('', [MasterSheetsController::class, 'destroy'])->name('destroy');
                        Route::get('/print', [ResultsPrintoutController::class, 'master'])->name('print');
                    });
                });

                Route::get('/add', fn (Competition $comp) => redirect(route('manage.competitions.results.create', $comp), 301))->name('manage.competitions.results.old.add');

                Route::get('/print-all', [ResultsPrintoutController::class, 'allSheets'])->name('comps.results.print-all');
            });

            // HEATS AND SERC ORDER
            Route::prefix('/heats-and-draws')->middleware('can:access,comp,"heats_and_draws"')->group(function () {


                Route::get('', [HeatsAndDrawsController::class, 'index'])->name('manage.competitions.heats_and_draws');
                Route::post('visibility', [HeatsAndDrawsController::class, 'visibility'])->name('manage.competitions.heats_and_draws.visibility');

                Route::prefix('heats')->name('manage.competitions.heats_and_draws.heats.')->group(function () {
                    Route::post('generate', [HeatsController::class, 'generate'])->name('generate');

                    Route::get('{event}/edit', [HeatsController::class, 'edit'])->name('edit');
                    Route::post('{event}/reset', [HeatsController::class, 'reset'])->name('reset');
                    Route::post('{event}/swap', [HeatsController::class, 'swap'])->name('swap');
                    Route::post('{event}/swapHeats', [HeatsController::class, 'swapHeats'])->name('swapHeats');
                    Route::post('{event}/assign', [HeatsController::class, 'assign'])->name('assign');
                    Route::post('{event}/unassign', [HeatsController::class, 'unassign'])->name('unassign');
                    Route::post('{event}/insertHeat', [HeatsController::class, 'insertHeat'])->name('insertHeat');
                    Route::post('{event}/deleteHeat', [HeatsController::class, 'deleteHeat'])->name('deleteHeat');
                });

                Route::prefix('draws')->name('manage.competitions.heats_and_draws.draws.')->group(function () {
                    Route::get('edit', [DrawsController::class, 'edit'])->name('edit');
                    Route::get('{serc}/edit', fn (Competition $comp) => redirect()->route('manage.competitions.heats_and_draws.draws.edit', $comp, 301))->whereNumber('serc')->name('old.edit');
                    Route::get('tank-setup', [DrawsController::class, 'tankSetup'])->name('tank_setup');
                    Route::post('tank-setup', [DrawsController::class, 'saveTankSetup'])->name('tank_setup.save');

                    Route::post('generate', [DrawsController::class, 'generate'])->name('generate');
                    Route::post('regenerate', [DrawsController::class, 'regenerate'])->name('regenerate');
                    Route::post('swap', [DrawsController::class, 'swap'])->name('swap');
                    Route::post('move', [DrawsController::class, 'move'])->name('move');
                    Route::post('assign', [DrawsController::class, 'assign'])->name('assign');
                    Route::post('remove', [DrawsController::class, 'remove'])->name('remove');
                    Route::post('add-tank', [DrawsController::class, 'addTank'])->name('addTank');
                    Route::post('remove-tank', [DrawsController::class, 'removeTank'])->name('removeTank');
                    Route::post('compact-tanks', [DrawsController::class, 'compactTanks'])->name('compactTanks');
                });
            });

            // PRINTABLES
            Route::prefix('printables')->middleware('can:access,comp,"printables"')->group(function () {

                Route::get('', [PrintableController::class, 'index'])->name('comps.printables');

                Route::get('serc-sheets/{serc}', [PrintableController::class, 'sercSheets'])->name('comps.printables.serc-sheets');

                Route::get('serc-marking-pack', [PrintableController::class, 'printSMS'])->name('comps.printables.serc-marking-pack');
                Route::get('chief-timekeeper-pack', [PrintableController::class, 'printCTP'])->name('comps.printables.chief-timekeeper-pack');
                Route::get('marshalling', [PrintableController::class, 'printMarshalling'])->name('comps.printables.marshalling');
            });
        });


        // ORGANISATIONS: Svelte pages in OrganisationLayout.
        // Before the organisation's routes, whose {organisation} would otherwise take /organisation/create
        Route::get('/organisation/create', [OrganisationCreateController::class, 'create'])->name('manage.organisations.create');
        Route::post('/organisation', [OrganisationCreateController::class, 'store'])->name('manage.organisations.store');
        Route::get('/organisation/{organisation}', [ManageOrganisationController::class, 'show'])->name('manage.organisations.show');
        Route::prefix('organisation/{organisation}')->middleware('can:access,organisation,"admin"')->group(function () {
            Route::get('/edit', [ManageOrganisationController::class, 'settings'])->name('manage.organisations.settings');
            Route::patch('', [ManageOrganisationController::class, 'update'])->name('manage.organisations.update');

            Route::name('manage.organisations.')->group(function () {
                Route::get('/accounts', [OrganisationAccountsController::class, 'index'])->name('accounts');
                Route::post('/accounts', [OrganisationAccountsController::class, 'invite'])->name('accounts.invite');
                Route::post('/accounts/{account}', [OrganisationAccountsController::class, 'update'])->name('accounts.update');
                Route::delete('/accounts/{account}', [OrganisationAccountsController::class, 'destroy'])->name('accounts.destroy');
                Route::delete('/invites/{invite}', [OrganisationAccountsController::class, 'cancelInvite'])->name('accounts.invites.destroy');

                Route::get('/officials', [OrganisationOfficialsController::class, 'index'])->name('officials');
                Route::get('/officials/export', [OrganisationOfficialsController::class, 'export'])->name('officials.export');
                Route::post('/officials/add', [OrganisationOfficialsController::class, 'store'])->name('officials.add');

                Route::get('/championships', [ChampionshipController::class, 'index'])->name('championships');
                Route::post('/championships', [ChampionshipController::class, 'store'])->name('championships.store');
                Route::get('/championships/{championship}', [ChampionshipController::class, 'show'])->name('championships.show');
                Route::delete('/championships/{championship}', [ChampionshipController::class, 'destroy'])->name('championships.destroy');
                Route::post('/championships/{championship}/competitions', [ChampionshipController::class, 'addCompetition'])->name('championships.competitions.store');
                Route::delete('/championships/{championship}/competitions/{competition}', [ChampionshipController::class, 'removeCompetition'])->name('championships.competitions.destroy');

                // Formulas before Scoring templates, whose {template} would otherwise take result-schemas
                Route::get('/scoring', [OrganisationScoringController::class, 'index'])->name('scoring');
                Route::get('/scoring/result-schemas/create', [OrganisationScoringController::class, 'createFormula'])->name('scoring.formulas.create');
                Route::post('/scoring/result-schemas', [OrganisationScoringController::class, 'storeFormula'])->name('scoring.formulas.store');
                Route::get('/scoring/result-schemas/{formula}/edit', [OrganisationScoringController::class, 'editFormula'])->name('scoring.formulas.edit');
                Route::post('/scoring/result-schemas/{formula}', [OrganisationScoringController::class, 'updateFormula'])->name('scoring.formulas.update');
                Route::delete('/scoring/result-schemas/{formula}', [OrganisationScoringController::class, 'destroyFormula'])->name('scoring.formulas.destroy');

                Route::get('/scoring/create', [OrganisationScoringController::class, 'createTemplate'])->name('scoring.templates.create');
                Route::post('/scoring', [OrganisationScoringController::class, 'storeTemplate'])->name('scoring.templates.store');
                Route::get('/scoring/{template}/edit', [OrganisationScoringController::class, 'editTemplate'])->whereNumber('template')->name('scoring.templates.edit');
                Route::post('/scoring/{template}', [OrganisationScoringController::class, 'updateTemplate'])->whereNumber('template')->name('scoring.templates.update');
                Route::delete('/scoring/{template}', [OrganisationScoringController::class, 'destroyTemplate'])->whereNumber('template')->name('scoring.templates.destroy');

                Route::get('/entry-forms', [EntryFormTemplatesController::class, 'index'])->name('entry_forms');
                Route::post('/entry-forms/{template}', [EntryFormTemplatesController::class, 'update'])->whereNumber('template')->name('entry_forms.update');
                Route::delete('/entry-forms/{template}', [EntryFormTemplatesController::class, 'destroy'])->whereNumber('template')->name('entry_forms.destroy');

                // Still /infractions, so old links work
                Route::get('/infractions', [ViolationCodesController::class, 'index'])->name('violations');
                Route::post('/infractions', [ViolationCodesController::class, 'store'])->name('violations.store');
                Route::patch('/infractions/{type}/{code}', [ViolationCodesController::class, 'update'])->whereIn('type', ['dq', 'pen'])->whereNumber('code')->name('violations.update');
                Route::delete('/infractions/{type}/{code}', [ViolationCodesController::class, 'destroy'])->whereIn('type', ['dq', 'pen'])->whereNumber('code')->name('violations.destroy');
            });
        });

        Route::prefix('accounts')->group(function () {
            Route::get('search/{email}', [AccountController::class, 'search'])->name('accounts.search');
        });

        Route::get('/comp/results/view-schema/{sheet}', [ResultSheetsController::class, 'old'])->name('manage.competitions.results.old.view-schema');
        Route::get('/comp/results/view-schema/{sheet}/print', [ResultsPrintoutController::class, 'old'])->defaults('kind', 'breakdown')->name('manage.competitions.results.old.print-breakdown');
        Route::get('/comp/results/view-schema/{sheet}/print-basic', [ResultsPrintoutController::class, 'old'])->defaults('kind', 'standings')->name('manage.competitions.results.old.print-standings');
    });


    Route::prefix('/admin')->middleware('isAdmin')->group(function () {
        Route::get('', [AdminCompetitionsController::class, 'index'])->name('manage.admin.competitions.index');
        Route::get('/competition/{comp}', [AdminCompetitionsController::class, 'show'])->name('manage.admin.competitions.show');
        Route::post('/competition/{comp}/update', [AdminCompetitionsController::class, 'update'])->name('manage.admin.competitions.update');

        Route::get('/activity', [AdminActivityController::class, 'show'])->name('manage.admin.activity');

        Route::get('/users', [AdminUsersController::class, 'index'])->name('manage.admin.users.index');
        Route::get('/users/create', [AdminUsersController::class, 'create'])->name('manage.admin.users.create');
        Route::post('/users', [AdminUsersController::class, 'store'])->name('manage.admin.users.store');
        Route::get('/users/{user}', [AdminUsersController::class, 'show'])->name('manage.admin.users.show');
        Route::post('/users/{user}/full-account', [AdminUsersController::class, 'makeFullAccount'])->name('manage.admin.users.full-account');
        Route::post('/users/{user}/login-qr', [AdminUsersController::class, 'loginQr'])->name('manage.admin.users.login-qr');
        Route::get('/login-qr/{loginToken}', [AdminUsersController::class, 'loginQrStatus'])->name('manage.admin.login-qr.status');

        Route::resource('serc/marking-points', AdminMarkingPointTemplatesController::class)->except(['show'])->names('manage.admin.marking-point-templates');
    });

    // an accepted, declined or cancelled invite no longer exists, so it's sent on like any other invalid one
    Route::prefix('invite/{invite}/{email}')->missing(fn () => AccountInviteController::invalidInvite())->group(function () {
        Route::get('', [AccountInviteController::class, 'show'])->name('invite.show');
        Route::post('accept', [AccountInviteController::class, 'accept'])->name('manage.invite.accept');
        Route::post('decline', [AccountInviteController::class, 'decline'])->name('manage.invite.decline');
        Route::post('accept/new-acc', [AccountInviteController::class, 'acceptNewAccount'])->name('manage.invite.accept-new-account');
        Route::post('decline/new-acc', [AccountInviteController::class, 'declineNewAccount'])->name('manage.invite.decline-new-account');
    });
});
