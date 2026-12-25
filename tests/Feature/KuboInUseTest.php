<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\Attendance;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The question kubo asks a school's server before a big change, run on KUBO's own tables. */
class KuboInUseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_sees_marks_saved_in_the_last_half_hour(): void
    {
        $this->assertSame('', $this->ask());

        AssessmentScore::factory()->create(['user_id' => Student::factory()->create()->id, 'assessment_id' => Assessment::factory()->create(['max_score' => 100])->id, 'score' => 50]);
        DB::table('assessment_scores')->update(['updated_at' => now()->subMinutes(4)]);
        $this->assertSame("IN-USE 4 marks\n", $this->ask());

        DB::table('assessment_scores')->update(['updated_at' => now()->subMinutes(31)]);
        $this->assertSame('', $this->ask());
    }

    #[Test]
    public function registers_have_a_time_too(): void
    {
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn((new Attendance)->getTable(), 'updated_at'));
    }

    private function ask(): string
    {
        preg_match("/^IN_USE_SCRIPT='\nphp artisan tinker --execute='\"'\"'\n(.*?)\n'\"'\"'/ms", file_get_contents(base_path('tools/kubo/kubo')), $php);
        ob_start();
        eval($php[1]);

        return ob_get_clean();
    }
}
