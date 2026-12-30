<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\EntryForm;
use App\Models\EntryFormTemplate;
use App\Models\League;
use App\Models\OnlineEntry;
use App\Models\Organisation\Organisation;
use App\Models\SpeedEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Copying a past Online entry into another competition, and an organisation's Entry form templates.
 */
class EntryCopyTest extends TestCase
{
    use RefreshDatabase;

    private User $organiser;

    private User $entrant;

    private Organisation $organisation;

    private Competition $old;

    private Competition $new;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        $this->organiser = User::factory()->create();
        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->organisation = new Organisation();
        $this->organisation->forceFill(['name' => 'Test Org'])->save();
        $this->organisation->addAccount($this->organiser, ['admin']);
        $this->old = $this->competition('Old Champs', '2026-07-01');
        $this->new = $this->competition('New Champs', '2026-08-01');
    }

    private function competition(string $name, string $when): Competition
    {
        $comp = new Competition();
        $comp->forceFill([
            'name' => $name, 'when' => $when, 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false, 'organisation' => $this->organisation->id,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => true, 'show_competition' => false,
        ])->save();

        return $comp;
    }

    private function form(Competition $comp, array $more = []): EntryForm
    {
        $form = $comp->entryForm()->first() ?? new EntryForm();
        $form->forceFill(['competition' => $comp->id, 'enabled' => true, 'closes_at' => '2026-06-20 17:00:00', 'enters' => 'club', ...$more])->save();

        return $form->refresh();
    }

    private function league(Competition $comp, string $name): int
    {
        $league = new League();
        $league->forceFill(['competition' => $comp->id, 'name' => $name])->save();

        return $league->id;
    }

    private function event(Competition $comp, SpeedEvent $event): int
    {
        $speed = new CompetitionSpeedEvent();
        $speed->forceFill(['competition' => $comp->id, 'event' => $event->id, 'scorable_entity' => 'competitor', 'record' => 0])->save();

        return $speed->id;
    }

    private function item(string $kind, string $name, array $children = [], array $more = []): array
    {
        return ['id' => "$kind-" . md5($name), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], ...$more, 'children' => $children];
    }

    private function bath(): array
    {
        return [$this->item('club', 'Bath', [$this->item('team', 'A', [$this->item('competitor', 'Sam'), $this->item('competitor', 'Alex')])])];
    }

    private function sent(Competition $comp, array $items, array $answers = [], ?User $user = null): OnlineEntry
    {
        $user ??= $this->entrant;
        $entry = OnlineEntry::create(['competition' => $comp->id, 'draft' => []]);
        $entry->accounts()->attach($user, ['competition' => $comp->id]);
        $this->actingAs($user)->post(route('manage.my_entries.send', $entry), ['items' => $items, 'answers' => $answers, 'total' => 0, 'confirmed' => 1])
            ->assertSessionHasNoErrors();

        return $entry->refresh();
    }

    private function start(array $data)
    {
        return $this->actingAs($this->entrant)->post(route('manage.my_entries.store', $this->new), $data);
    }

    /** Copies it, and gives what was made */
    private function copy(OnlineEntry $from, array $lost): OnlineEntry
    {
        $this->start(['copy' => $from->id])->assertSessionHasNoErrors()->assertSessionHas('copied', ['lost' => $lost]);

        return OnlineEntry::where('competition', $this->new->id)->sole();
    }

    private function saveTemplate(Competition $comp, array $data)
    {
        return $this->actingAs($this->organiser)->post(route('manage.competitions.entry_form.save_template', $comp), $data);
    }

    private function startFrom(EntryFormTemplate $template, ?Competition $comp = null)
    {
        return $this->actingAs($this->organiser)->post(route('manage.competitions.entry_form.from_template', $comp ?? $this->new), ['template' => $template->id]);
    }

    // Copying an entry

    public function test_a_past_entry_is_copied(): void
    {
        $this->form($this->old);
        $this->form($this->new);
        $from = $this->sent($this->old, $this->bath());

        $this->get(route('manage.my_entries.start', $this->new))->assertInertia(fn (Assert $page) => $page
            ->has('past', 1)->where('past.0.id', $from->id)->where('past.0.competition', 'Old Champs')->where('past.0.title', 'Bath'));

        $copy = $this->copy($from, []);
        $this->assertSame('draft', $copy->status);
        $team = $copy->draft[0]['children'][0];
        $this->assertSame(['Bath', 'A', 'Sam', 'Alex'], [$copy->draft[0]['name'], $team['name'], ...array_column($team['children'], 'name')]);
        // its own items, and the past one is as it was
        $this->assertNotSame($from->draft[0]['id'], $copy->draft[0]['id']);
        $this->assertSame('sent', $from->refresh()->status);

        $this->get(route('manage.my_entries.show', $copy))->assertInertia(fn (Assert $page) => $page->where('copied.lost', []));
        $this->get(route('manage.my_entries.show', $copy))->assertInertia(fn (Assert $page) => $page->where('copied', null));
    }

    public function test_only_their_own_sent_entries(): void
    {
        $this->form($this->old);
        $this->form($this->new);
        $theirs = $this->sent($this->old, $this->bath(), user: User::factory()->create());
        $draft = OnlineEntry::create(['competition' => $this->old->id, 'draft' => $this->bath()]);
        $draft->accounts()->attach($this->entrant, ['competition' => $this->old->id]);

        $this->actingAs($this->entrant)->get(route('manage.my_entries.start', $this->new))->assertInertia(fn (Assert $page) => $page->has('past', 0));
        foreach ([$theirs->id, $draft->id, 'nonsense', ['x']] as $id) {
            $this->start(['copy' => $id])->assertSessionHasErrors('copy');
        }
        $this->assertFalse(OnlineEntry::where('competition', $this->new->id)->exists());
    }

    public function test_copying_still_needs_the_code_and_an_open_form(): void
    {
        $this->form($this->old);
        $form = $this->form($this->new, ['code' => 'BULSCA123']);
        $from = $this->sent($this->old, $this->bath());

        $this->start(['copy' => $from->id])->assertSessionHasErrors('code');
        $form->update(['closes_at' => now()->subHour()]);
        $this->start(['copy' => $from->id, 'code' => 'BULSCA123'])->assertSessionHasErrors('code');
        $form->update(['closes_at' => now()->addDay()]);
        $this->start(['copy' => $from->id, 'code' => 'bulsca123'])->assertSessionHasNoErrors();
    }

    public function test_leagues_go_by_name_and_seed_times_by_the_kind_of_event(): void
    {
        [$carry, $tow] = array_map(function ($name) {
            $event = new SpeedEvent();
            $event->forceFill(['name' => $name])->save();

            return $event;
        }, ['Manikin Carry', 'Rope Throw']);
        $this->form($this->old);
        $this->form($this->new);
        $open = $this->league($this->old, 'Open');
        $masters = $this->league($this->old, 'Masters');
        $this->league($this->new, 'Juniors');
        $newOpen = $this->league($this->new, 'open ');
        [$oldCarry, $oldTow] = [$this->event($this->old, $carry), $this->event($this->old, $tow)];
        $newCarry = $this->event($this->new, $carry);

        $from = $this->sent($this->old, [$this->item('club', 'Bath', [$this->item('team', 'A', [
            $this->item('competitor', 'Sam', [], ['seeds' => [$oldCarry => '01:23.45', $oldTow => '00:20.00']]),
        ], ['leagues' => [$open, $masters]])])]);

        $team = $this->copy($from, ['Leagues: Masters', 'Seed times: Rope Throw'])->draft[0]['children'][0];
        $this->assertSame([$newOpen], $team['leagues']);
        $this->assertSame([$newCarry => '01:23.45'], $team['children'][0]['seeds']);
    }

    public function test_forms_that_take_different_things(): void
    {
        $this->form($this->old);
        $open = $this->league($this->old, 'Open');
        $newOpen = $this->league($this->new, 'Open');
        $items = $this->bath();
        $items[0]['children'][0]['leagues'] = [$open];
        $from = $this->sent($this->old, $items);

        $club = "Your club, as this form doesn't ask for one";
        $this->form($this->new, ['enters' => 'team']);
        $copy = $this->copy($from, [$club]);
        $this->assertSame(['team', 'A', 2], [$copy->draft[0]['kind'], $copy->draft[0]['name'], count($copy->draft[0]['children'])]);
        $copy->delete();

        $this->form($this->new, ['enters' => 'team', 'ask_competitors' => false]);
        $copy = $this->copy($from, [$club, "Your competitors, as this form doesn't have a place for them"]);
        $this->assertSame([], $copy->draft[0]['children']);
        $copy->delete();

        // on their own, they keep their team's league
        $this->form($this->new, ['enters' => 'individual', 'ask_competitors' => true]);
        $copy = $this->copy($from, [$club, 'Your teams, as this form is for individuals']);
        $this->assertSame([['Sam', [$newOpen]], ['Alex', [$newOpen]]], array_map(fn ($item) => [$item['name'], $item['leagues']], $copy->draft));
    }

    public function test_teams_go_in_a_club_to_name(): void
    {
        $this->form($this->old, ['enters' => 'team']);
        $this->form($this->new);
        $from = $this->sent($this->old, $this->bath()[0]['children']);

        $copy = $this->copy($from, []);
        $this->assertSame(['club', '', 'A'], [$copy->draft[0]['kind'], $copy->draft[0]['name'], $copy->draft[0]['children'][0]['name']]);
        $this->assertCount(2, $copy->draft[0]['children'][0]['children']);
    }

    public function test_removed_names_dont_come_back(): void
    {
        $this->form($this->old);
        $this->form($this->new);
        $from = $this->sent($this->old, $this->bath());
        $from->removeNames();

        $copy = $this->copy($from, ['Your competitors, as you removed their names']);
        $this->assertSame('A', $copy->draft[0]['children'][0]['name']);
        $this->assertSame([], $copy->draft[0]['children'][0]['children']);
    }

    public function test_one_with_only_removed_names_isnt_offered(): void
    {
        $this->form($this->old, ['enters' => 'individual']);
        $this->form($this->new);
        $from = $this->sent($this->old, [$this->item('competitor', 'Sam')]);
        $from->removeNames();

        $this->get(route('manage.my_entries.start', $this->new))->assertInertia(fn (Assert $page) => $page->has('past', 0));
        $this->start(['copy' => $from->id])->assertSessionHasErrors('copy');
    }

    // Answers, through a template

    /** The old form with a question from a template, one added since, and the new form started from it */
    private function formsFromTemplate(): array
    {
        $form = $this->form($this->old);
        $ask = fn ($label, $more = []) => $form->questions()->create(['scope' => 'entry', 'type' => 'text', 'label' => $label, 'position' => 1, ...$more]);
        $food = $ask('Food', ['scope' => 'competitor']);
        $size = $ask('Size', ['type' => 'choice', 'choices' => [['id' => 'small', 'label' => 'Small', 'price' => null], ['id' => 'large', 'label' => 'Large', 'price' => null]]]);
        $this->saveTemplate($this->old, ['name' => 'League'])->assertSessionHasNoErrors();
        $note = $ask('Note');

        $this->startFrom(EntryFormTemplate::sole())->assertSessionHasNoErrors();
        $new = $this->form($this->new);
        $new->questions()->create(['scope' => 'entry', 'type' => 'text', 'label' => 'Note', 'position' => 9]);

        $items = $this->bath();
        $items[0]['children'][0]['children'][0]['answers'] = [$food->id => 'Vegan'];
        $from = $this->sent($this->old, $items, [$size->id => 'large', $note->id => 'Hello']);

        return [$from, $new->questions()->where('label', 'Food')->sole(), $new->questions()->where('label', 'Size')->sole()];
    }

    public function test_answers_only_copy_through_a_shared_template(): void
    {
        [$from, $food, $size] = $this->formsFromTemplate();

        // Note is worded the same on both, but isn't from the template
        $copy = $this->copy($from, ['Answers: Note']);
        $this->assertSame([$size->id => 'large'], $copy->answers);
        $this->assertSame([$food->id => 'Vegan'], $copy->draft[0]['children'][0]['children'][0]['answers']);
    }

    public function test_a_question_that_changed_doesnt_take_the_old_answer(): void
    {
        [$from, $food, $size] = $this->formsFromTemplate();
        // one becomes a different question, and one loses the choice
        $this->actingAs($this->organiser)->post(route('manage.competitions.entry_questions.update', [$this->new, $food]), [
            'scope' => 'team', 'type' => 'text', 'label' => 'Nickname', 'required' => 0,
        ])->assertSessionHasNoErrors();
        $size->update(['choices' => [['id' => 'small', 'label' => 'Small', 'price' => null]]]);

        $this->assertNull($food->refresh()->template_key);
        $copy = $this->copy($from, ['Answers: Size, Note, Food']);
        $this->assertNull($copy->answers);
        $this->assertStringNotContainsString('Vegan', json_encode($copy->draft));
    }

    public function test_deleted_answers_dont_come_back(): void
    {
        [$from] = $this->formsFromTemplate();
        $from->deleteAnswers();

        $copy = $this->copy($from, ["Your answers to the Organiser's questions, as they've been deleted"]);
        $this->assertNull($copy->answers);
        $this->assertStringNotContainsString('Vegan', json_encode($copy->draft));
    }

    // Templates

    public function test_a_form_starts_from_a_template_as_its_own_copy(): void
    {
        $form = $this->form($this->old, ['enters' => 'team', 'team_price' => 2000, 'intro' => 'Hello', 'code' => 'BULSCA123', 'pay_by' => '2026-06-25']);
        $form->questions()->create(['scope' => 'entry', 'type' => 'quantity', 'label' => 'Shirts', 'unit_price' => 1000, 'position' => 1]);
        $form->questions()->create(['scope' => 'entry', 'type' => 'text', 'label' => 'Gone', 'position' => 2])->forceFill(['archived_at' => now()])->save();
        $this->saveTemplate($this->old, ['name' => 'League'])->assertSessionHasNoErrors();
        $template = EntryFormTemplate::sole();

        $this->startFrom($template)->assertSessionHasNoErrors();
        $new = $this->new->entryForm()->first();
        $this->assertSame(['team', 2000, 'Hello'], [$new->enters, $new->team_price, $new->intro]);
        // not what belongs to the competition
        $this->assertSame([false, null, null, null], [$new->enabled, $new->closes_at, $new->code, $new->pay_by]);
        $this->assertSame([['Shirts', 1000]], $new->questions->map(fn ($question) => [$question->label, $question->unit_price])->all());

        // changing the template doesn't change it, or the other way round
        $form->update(['team_price' => 9900]);
        $form->questions()->first()->update(['label' => 'Hoodies']);
        $this->saveTemplate($this->old, ['replace' => $template->id])->assertSessionHasNoErrors();
        $this->assertSame([9900, 'Hoodies'], [$template->refresh()->settings['team_price'], $template->questions[0]['label']]);
        $this->assertSame([2000, 'Shirts'], [$new->refresh()->team_price, $new->questions()->sole()->label]);
        $new->questions()->sole()->update(['label' => 'Hats']);
        $this->assertSame('Hoodies', $template->refresh()->questions[0]['label']);
    }

    public function test_a_form_people_have_started_cant_be_replaced(): void
    {
        $this->form($this->old);
        $this->saveTemplate($this->old, ['name' => 'League']);
        $this->form($this->new, ['enters' => 'team']);
        OnlineEntry::create(['competition' => $this->new->id, 'draft' => []]);

        $this->startFrom(EntryFormTemplate::sole())->assertSessionHasErrors('template');
        $this->assertSame('team', $this->new->entryForm()->first()->enters);
    }

    public function test_only_the_organisations_own_organisers_and_templates(): void
    {
        $this->form($this->old);
        $this->saveTemplate($this->old, ['name' => 'League']);
        $this->saveTemplate($this->old, ['name' => 'League'])->assertSessionHasErrors('name');
        $template = EntryFormTemplate::sole();

        // the competition's Organiser, but not the organisation's: can use one, not save one
        $organiser = User::factory()->create();
        $this->old->addAccount($organiser, ['admin']);
        $this->new->addAccount($organiser, ['admin']);
        $this->actingAs($organiser)->post(route('manage.competitions.entry_form.save_template', $this->old), ['name' => 'Mine'])->assertForbidden();
        $this->get(route('manage.competitions.entry_form', $this->old))->assertInertia(fn (Assert $page) => $page->where('templates.canSave', false)->has('templates.choices', 1));
        $this->post(route('manage.competitions.entry_form.from_template', $this->new), ['template' => $template->id])->assertSessionHasNoErrors();
        $this->get(route('manage.organisations.entry_forms', $this->organisation))->assertForbidden();

        // another organisation's
        $other = new Organisation();
        $other->forceFill(['name' => 'Other Org'])->save();
        $other->addAccount($this->organiser, ['admin']);
        $this->actingAs($this->organiser)->delete(route('manage.organisations.entry_forms.destroy', [$other, $template]))->assertNotFound();
        $this->post(route('manage.organisations.entry_forms.update', [$other, $template]), ['name' => 'Taken'])->assertNotFound();
        $this->new->entryForm()->delete();
        $this->new->forceFill(['organisation' => $other->id])->save();
        $this->startFrom($template)->assertSessionHasErrors('template');
        $this->new->forceFill(['organisation' => null])->save();
        $this->new->addAccount($this->organiser, ['admin']);
        $this->startFrom($template)->assertSessionHasErrors('template');
    }

    public function test_templates_are_renamed_and_deleted(): void
    {
        $this->form($this->old);
        $this->saveTemplate($this->old, ['name' => 'League']);
        $template = EntryFormTemplate::sole();
        $this->startFrom($template);

        $this->get(route('manage.organisations.entry_forms', $this->organisation))->assertInertia(fn (Assert $page) => $page
            ->component('Manage/Organisation/EntryFormTemplates')->where('templates.0.name', 'League')->where('templates.0.enters', 'club'));
        $this->post(route('manage.organisations.entry_forms.update', [$this->organisation, $template]), ['name' => 'Finals'])->assertSessionHasNoErrors();
        $this->assertSame('Finals', $template->refresh()->name);
        $this->delete(route('manage.organisations.entry_forms.destroy', [$this->organisation, $template]))->assertSessionHasNoErrors();
        $this->assertNotNull($this->new->entryForm()->first());
        $this->assertSame(0, EntryFormTemplate::count());
    }
}
