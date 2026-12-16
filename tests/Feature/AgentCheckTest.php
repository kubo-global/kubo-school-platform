<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Everything the web pages change, an agent can change by command too, or
 * config/agents.php says why a person does it (kubo:agent-check).
 */
class AgentCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_action_is_on_the_map(): void
    {
        $this->artisan('kubo:agent-check')
            ->expectsOutput('Every action is on the map.')
            ->assertExitCode(0);
    }

    public function test_a_new_action_without_a_command_or_a_reason_fails(): void
    {
        Route::post('settings/something-new', fn () => 'ok');
        Route::getRoutes()->refreshNameLookups();

        $this->artisan('kubo:agent-check')
            ->expectsOutputToContain('POST settings/something-new changes something and is not in config/agents.php')
            ->assertExitCode(1);
    }

    public function test_a_command_that_does_not_exist_fails(): void
    {
        config(['agents.routes.POST settings/logo' => ['command' => 'kubo:no-such-command']]);

        $this->artisan('kubo:agent-check')
            ->expectsOutputToContain('POST settings/logo: there is no command kubo:no-such-command.')
            ->assertExitCode(1);
    }

    public function test_an_entry_without_a_route_fails(): void
    {
        config(['agents.routes.POST settings/gone' => ['todo' => 'nothing']]);

        $this->artisan('kubo:agent-check')
            ->expectsOutputToContain('POST settings/gone is in config/agents.php but no route matches it')
            ->assertExitCode(1);
    }

    public function test_the_todo_list_cannot_grow(): void
    {
        // One below what is open today, so the test holds as the list shrinks.
        $open = collect(config('agents.routes'))->merge(config('agents.livewire'))->filter(fn ($e) => isset($e['todo']))->count();
        config(['agents.todo_baseline' => $open - 1]);

        $this->artisan('kubo:agent-check')
            ->expectsOutputToContain('more than the '.($open - 1).' allowed')
            ->assertExitCode(1);
    }

    public function test_json_for_an_agent(): void
    {
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('kubo:agent-check', ['--json' => true]));
        $out = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertTrue($out['ok']);
        $this->assertSame('kubo:structure', collect($out['actions'])->firstWhere('action', 'POST settings/grade')['says']);
        $this->assertSame('person', collect($out['actions'])->firstWhere('action', 'POST health/notes')['kind']);
    }
}
