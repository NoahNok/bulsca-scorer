<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Who can open a competition's Management pages. It goes through every route there is, so a new page is checked
 * without being added here.
 */
class CompetitionAccessTest extends TestCase
{
    use RefreshDatabase;

    private Competition $comp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Access Champs', 'when' => now()->addMonth(), 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => true, 'show_competition' => false,
        ])->save();
    }

    /** @return string[] every page that only needs a competition, as its path with {comp} in it */
    private function pages(): array
    {
        $pages = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getDomain(), 'app.')
                && in_array('GET', $route->methods())
                && $route->parameterNames() === ['comp']
                // Entrants' own, and Admin
                && !str_starts_with($route->uri(), 'my-entries/')
                && !str_starts_with($route->uri(), 'admin/'))
            ->map(fn ($route) => $route->uri())->values()->all();

        // so it can't pass by finding none
        $this->assertContains('comps/{comp}/finance', $pages);
        $this->assertGreaterThan(20, count($pages));

        return $pages;
    }

    private function open(string $page)
    {
        return $this->get($this->appUrl('/' . str_replace('{comp}', $this->comp->id, $page)));
    }

    public function test_finance_access_only_opens_finance(): void
    {
        $treasurer = User::factory()->create();
        $this->comp->addAccount($treasurer, ['finance']);
        $this->actingAs($treasurer);

        $opened = array_filter($this->pages(), function (string $page) {
            $status = $this->open($page)->baseResponse->getStatusCode();
            $this->assertContains($status, [200, 403], $page);

            return $status === 200;
        });

        $this->assertEqualsCanonicalizing(['comps/{comp}/finance', 'comps/{comp}/finance/payments.csv'], array_values($opened));
    }

    public function test_basic_accounts_open_nothing(): void
    {
        $basic = User::factory()->create(['judge_only' => true]);
        // even if they've somehow been given access
        $this->comp->addAccount($basic, ['admin']);
        $this->actingAs($basic);

        foreach ($this->pages() as $page) {
            $this->assertSame(route('manage.my_entries.index'), $this->open($page)->headers->get('Location'), $page);
        }
    }
}
