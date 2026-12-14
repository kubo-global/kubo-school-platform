<?php

namespace Tests\Feature;

use App\Console\Commands\DesignCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The views keep to the design system (docs/design-system.md), and the pages
 * before sign-in wear it: no glows, no blur, nothing see-through.
 */
class DesignSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_views_keep_to_the_design_system(): void
    {
        $this->artisan('kubo:design-check')
            ->expectsOutput('The views keep to the design system.')
            ->assertExitCode(0);
    }

    public function test_a_count_over_its_baseline_fails_and_says_where(): void
    {
        config(['design.rules.small-text.baseline' => 0]);

        $this->artisan('kubo:design-check')
            ->expectsOutputToContain('over  small-text')
            ->expectsOutput('The views break the design system.')
            ->assertExitCode(1);
    }

    public function test_a_pair_below_its_contrast_fails(): void
    {
        config(['design.contrast' => [['control', 'white', 7.0, 'too strict on purpose']]]);

        $this->artisan('kubo:design-check')
            ->expectsOutputToContain('low   contrast     control on white')
            ->assertExitCode(1);
    }

    public function test_json_for_an_agent(): void
    {
        $this->artisan('kubo:design-check --json')->assertExitCode(0);

        \Artisan::call('kubo:design-check', ['--json' => true]);
        $out = json_decode(\Artisan::output(), true);

        $this->assertSame('design-check', $out['command']);
        $this->assertTrue($out['ok']);
        $this->assertSame(0, $out['exit']);
        $this->assertContains('offline', array_column($out['rules'], 'rule'));
        $this->assertNotEmpty($out['contrast']);
    }

    public function test_contrast_ratio_matches_wcag(): void
    {
        $this->assertEqualsWithDelta(21.0, DesignCheck::ratio('#ffffff', '#000000'), 0.01);
        $this->assertEqualsWithDelta(1.0, DesignCheck::ratio('#3d5494', '#3d5494'), 0.01);
        // #767676 on white is the well-known 4.54:1 edge of AA.
        $this->assertEqualsWithDelta(4.54, DesignCheck::ratio('#767676', '#ffffff'), 0.01);
    }

    public function test_every_font_the_css_names_is_on_the_server(): void
    {
        preg_match_all("~url\\('(/fonts/[^']+)'\\)~", file_get_contents(resource_path('css/app.css')), $m);

        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $path) {
            $this->assertFileExists(public_path(ltrim($path, '/')), "app.css names {$path}, but the school server would not have it.");
        }
    }

    public function test_the_staff_login_is_plain_and_points_to_the_student_login(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee("Who's logging in?", false)
            ->assertSee('Staff')
            ->assertSee('Pupil')
            ->assertSee(route('student-login.select-grade'), false)
            ->assertDontSee('backdrop-blur', false)
            ->assertDontSee('bg-white/10', false)
            ->assertDontSee('fonts.googleapis', false)
            ->assertDontSee('font-hand', false);
    }

    public function test_the_staff_login_names_the_school_and_has_one_main_button(): void
    {
        \App\Models\School::factory()->create(['name' => 'Sunrise Lower Basic School']);

        $html = $this->get(route('login'))
            ->assertOk()
            ->assertSee('Sunrise Lower Basic School')
            ->getContent();

        // Choosing yourself is a tile; logging in is the one yellow button.
        $this->assertSame(1, substr_count($html, 'type="submit"'));
    }

    public function test_the_pupil_login_goes_back_to_the_start(): void
    {
        $this->get(route('student-login.select-grade'))
            ->assertOk()
            ->assertSee('What grade are you in?')
            ->assertSee(route('login'), false)
            ->assertDontSee('backdrop-blur', false);
    }
}
