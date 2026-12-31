<?php

namespace App\Console\Commands;

use ALajusticia\Logins\Models\Login;
use App\Models\Competition;
use App\Models\CompetitionVisit;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryInvite;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes personal data once the privacy policy says it's no longer kept. Keep the periods here
 * in step with the retention section of the privacy policy.
 */
class PruneRetainedData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'retention:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Deletes old login records, competition visits, answers in online entries, log files, and unused WhatIf competitions and accounts.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // logins unused for a year, and ones signed out over a month ago
        $logins = Login::withoutGlobalScopes()->withTrashed()
            ->where(fn($query) => $query
                ->where('last_activity_at', '<', now()->subYear())
                ->orWhere('deleted_at', '<', now()->subMonth()))
            ->forceDelete();

        // "Recent" on the Management home only needs the last year
        $visits = CompetitionVisit::where('visited_at', '<', now()->subYear())->delete();

        // answers to an Entry form's Questions, once the Organiser's period after the competition is up
        $answers = 0;

        EntryForm::with('getCompetition')->lazyById()
            ->filter(fn (EntryForm $form) => $form->answersDeletedOn()->isPast())
            ->each(function (EntryForm $form) use (&$answers) {
                foreach ($form->getCompetition->onlineEntries()->whereNull('answers_deleted_at')->pluck('id') as $id) {
                    DB::transaction(fn () => OnlineEntry::lockForUpdate()->find($id)?->deleteAnswers());
                    $answers++;
                }
            });

        // invites to help with an Online entry, once the competition is over
        $entryInvites = OnlineEntryInvite::whereHas('entry.getCompetition', fn ($query) => $query->whereDate('when', '<', now(EntryForm::TIMEZONE)->toDateString()))->delete();

        // log files not written to for 14 days; the daily channel prunes its own, this also catches the old single laravel.log
        $logFiles = 0;

        foreach (glob(storage_path('logs/*.log')) as $log) {
            if (filemtime($log) < now()->subDays(14)->timestamp) {
                unlink($log);
                $logFiles++;
            }
        }

        // WhatIf competitions untouched for 14 days, then accounts left with none (new ones get 14 days to start one)
        Config::set('database.default', 'whatif');

        try {
            $whatIfCompetitions = Competition::whereNotNull('wi_user')->where('updated_at', '<', now()->subDays(14))->delete();

            $whatIfAccounts = User::where('created_at', '<', now()->subDays(14))->whereDoesntHave('getWhatIfEditors')->delete();
        } finally {
            Config::set('database.default', 'mysql');
        }

        // One summary a run, so it's clear the privacy policy's deletions are happening
        Log::info('Retained data pruned', [
            'retention.logins' => $logins,
            'retention.visits' => $visits,
            'retention.entry_answers' => $answers,
            'retention.entry_invites' => $entryInvites,
            'retention.log_files' => $logFiles,
            'retention.whatif_competitions' => $whatIfCompetitions,
            'retention.whatif_accounts' => $whatIfAccounts,
        ]);
    }
}
