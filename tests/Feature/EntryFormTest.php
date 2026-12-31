<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A competition's Entry form: Organisers set it up on app., and the link they share is on the main domain.
 */
class EntryFormTest extends TestCase
{
    use RefreshDatabase;

    private User $organiser;

    private Competition $comp;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-01 12:00:00');

        $this->organiser = User::factory()->create();
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs',
            'when' => '2026-07-01',
            'where' => 'Test Pool',
            'max_lanes' => 8,
            'anytimepin' => false,
            'seed_per_event' => false,
            'heats_per_event' => false,
            'use_seeds' => false,
            'show_competition' => true,
        ])->save();
        $this->comp->addAccount($this->organiser, ['owner']);
    }

    private function save(array $values = [])
    {
        return $this->actingAs($this->organiser)->post(route('manage.competitions.entry_form.update', $this->comp), array_merge([
            'enabled' => 1,
            'opens_at' => '',
            'closes_at' => '2026-06-20T18:00',
            'enters' => 'club',
            'ask_competitors' => 1,
            'ask_leagues' => 1,
            'intro' => 'Bring a towel.',
            'contact_email' => 'ask@example.com',
            'needs_code' => 0,
        ], $values));
    }

    private function enterPage()
    {
        return $this->get(route('landing.competition.enter', $this->comp->getSlug()));
    }

    public function test_the_page_starts_with_nothing_saved(): void
    {
        $this->actingAs($this->organiser)
            ->get(route('manage.competitions.entry_form', $this->comp))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manage/Competition/EntryForm')
                ->where('status', 'off')
                ->where('form.enters', 'club')
                ->where('form.code', null)
                ->where('newCode', fn ($code) => preg_match('/^[A-HJKMNP-Z2-9]{6}$/', $code) === 1));

        $this->assertSame(0, EntryForm::count());
    }

    public function test_only_organisers_with_full_access_can_set_it_up(): void
    {
        $helper = User::factory()->create();
        $this->comp->addAccount($helper, ['teams']);

        $this->actingAs($helper)->get(route('manage.competitions.entry_form', $this->comp))->assertForbidden();
        $this->actingAs($helper)->post(route('manage.competitions.entry_form.update', $this->comp))->assertForbidden();
        $this->actingAs($helper)->get(route('manage.competitions.entries', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->where('entryForm', null));
    }

    public function test_saving_can_go_on_to_questions(): void
    {
        $this->save(['then' => 'questions'])->assertRedirect(route('manage.competitions.entry_questions', $this->comp));
        $this->assertSame(1, EntryForm::count());
        $this->save(['then' => 'questions', 'closes_at' => ''])->assertSessionHasErrors('closes_at');
    }

    public function test_saving_twice_keeps_one_form(): void
    {
        $this->save()->assertSessionHasNoErrors();
        $this->save(['enters' => 'individual', 'team_limit' => 12])->assertSessionHasNoErrors();

        $form = EntryForm::sole();
        $this->assertSame('individual', $form->enters);
        $this->assertSame(12, (int) $form->team_limit);
        $this->assertEquals($this->comp->id, $form->competition);
    }

    public function test_times_are_uk_times(): void
    {
        $this->save(['opens_at' => '2026-06-10T09:00'])->assertSessionHasNoErrors();

        // summer time is an hour ahead of UTC
        $form = EntryForm::sole();
        $this->assertSame('2026-06-20 17:00:00', $form->closes_at->toDateTimeString());
        $this->assertSame('2026-06-10 08:00:00', $form->opens_at->toDateTimeString());

        $this->get(route('manage.competitions.entry_form', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->where('form.closes_at', '2026-06-20T18:00')->where('status', 'scheduled'));
        $this->enterPage()->assertSee('Saturday 20 June 2026 at 18:00');
    }

    public function test_it_needs_a_closing_time_after_it_opens(): void
    {
        $this->save(['closes_at' => ''])->assertSessionHasErrors('closes_at');
        $this->save(['opens_at' => '2026-06-21T09:00'])->assertSessionHasErrors('closes_at');
        $this->save(['closes_at' => '', 'enabled' => 0])->assertSessionHasNoErrors();
    }

    public function test_it_opens_and_closes_by_itself(): void
    {
        $this->save(['opens_at' => '2026-06-10T09:00']);
        $form = EntryForm::sole();

        $this->assertSame('scheduled', $form->status());
        Carbon::setTestNow('2026-06-10 08:00:00');
        $this->assertSame('open', $form->status());
        Carbon::setTestNow('2026-06-20 17:00:01');
        $this->assertSame('closed', $form->status());
    }

    public function test_an_organiser_can_choose_their_own_code(): void
    {
        $this->save(['needs_code' => 1, 'code' => ' bulsca123 '])->assertSessionHasNoErrors();

        $form = EntryForm::sole();
        $this->assertSame('BULSCA123', $form->code);
        $this->assertTrue($form->acceptsCode('Bulsca123 '));
        $this->assertFalse($form->acceptsCode('BULSCA124'));
        $this->assertFalse($form->acceptsCode(null));

        // turned off, anyone can enter
        $this->save(['code' => 'BULSCA123']);
        $this->assertNull($form->refresh()->code);
        $this->assertTrue($form->acceptsCode(null));
    }

    public function test_codes_are_letters_and_digits_only(): void
    {
        foreach (['', 'ABC', 'BULSCA 123', 'BULSCA-1', str_repeat('A', 21), "ABCD\nE"] as $code) {
            $this->save(['needs_code' => 1, 'code' => $code])->assertSessionHasErrors('code');
        }
    }

    public function test_the_public_page_says_what_is_needed(): void
    {
        $this->comp->getLeagues()->create(['name' => 'Open']);
        $this->save(['needs_code' => 1, 'code' => 'BULSCA123', 'intro' => 'Bring a <b>towel</b>.']);
        auth()->logout();

        $this->enterPage()
            ->assertOk()
            ->assertSee('One person for each club')
            ->assertSee('Team names, competitors', false)
            ->assertSee('leagues')
            ->assertSee('need the code')
            ->assertSee('Bring a <b>towel</b>.')
            ->assertSee('noindex')
            ->assertDontSee('BULSCA123')
            ->assertDontSee('seed times');
    }

    public function test_the_public_page_works_for_a_private_competition(): void
    {
        $this->comp->forceFill(['show_competition' => false])->save();
        $this->save();

        $this->enterPage()->assertOk();
    }

    public function test_the_public_page_is_not_found_until_it_is_turned_on(): void
    {
        $this->enterPage()->assertNotFound();
        $this->save(['enabled' => 0]);
        $this->enterPage()->assertNotFound();
    }

    public function test_the_public_page_says_when_entries_have_closed(): void
    {
        $this->save();
        Carbon::setTestNow('2026-06-21 12:00:00');

        $this->enterPage()->assertOk()->assertSee('Entries closed on Saturday 20 June 2026 at 18:00');
    }

    public function test_deleting_the_competition_deletes_its_form(): void
    {
        $this->save();
        $this->comp->delete();

        $this->assertSame(0, EntryForm::count());
    }

    public function test_taking_entries_needs_a_contact_email(): void
    {
        $this->save(['contact_email' => ''])->assertSessionHasErrors('contact_email');
        $this->save(['contact_email' => 'me'])->assertSessionHasErrors('contact_email');
        $this->save(['enabled' => 0, 'contact_email' => ''])->assertSessionHasNoErrors();
        $this->save()->assertSessionHasNoErrors();

        $this->enterPage()->assertSee('mailto:ask@example.com');
        Carbon::setTestNow('2026-06-21 12:00:00');
        $this->enterPage()->assertSee('want to enter, at <a href="mailto:ask@example.com"', false);
    }
}
