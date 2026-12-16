<?php

namespace Tests\Feature;

use App\Domain\Learning\Models\Skill;
use App\Models\Grade;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use KuboKolibri\Client\KolibriClient;
use KuboKolibri\Models\CurriculumMap;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * kubo:curriculum and kubo:mapping: the curriculum install and the mapper screen
 * by command, with a preview, a digest and a receipt. Kolibri is a stand-in here.
 */
class KolibriCommandsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Subject $math;

    private string $file;

    /** node id => what the stand-in Kolibri answers */
    private array $nodes = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create();
        $this->math = Subject::create(['name' => 'Mathematics', 'school_id' => $this->school->id]);
        foreach (range(1, 6) as $n) {
            Grade::factory()->create(['name' => "Grade {$n}", 'school_id' => $this->school->id]);
        }
        $this->file = tempnam(sys_get_temp_dir(), 'mapping');

        $nodes = &$this->nodes;
        $this->app->instance(KolibriClient::class, new class($nodes) extends KolibriClient
        {
            public function __construct(private array &$nodes) {}

            public function getContentNode(string $nodeId): ?array
            {
                return $this->nodes[$nodeId] ?? null;
            }

            public function searchContent(string $query, array $filters = []): Collection
            {
                return collect($this->nodes)->filter(fn ($n) => str_contains(strtolower($n['title']), strtolower($query)))->values();
            }
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function kubo(string $command, array $args = []): array
    {
        $code = Artisan::call($command, $args + ['--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    // ---- kubo:curriculum ---------------------------------------------------------------

    #[Test]
    public function a_curriculum_previews_in_counts_and_installs_with_a_receipt(): void
    {
        $list = $this->kubo('kubo:curriculum');
        $this->assertSame('none', $list['curricula']['gambia-mathematics']['state']);

        $preview = $this->kubo('kubo:curriculum', ['curriculum' => 'gambia-mathematics'])['preview'];
        $this->assertSame(['created' => 249, 'updated' => 0, 'unchanged' => 0, 'edges' => 105, 'links' => 186, 'shown_again' => 0, 'put_back' => 0], $preview['counts']);
        $this->assertStringContainsString('249 skills and content items added', $preview['changes'][0]);
        $this->assertSame(0, Skill::count(), 'a preview writes nothing');
        $this->assertSame(0, DB::transactionLevel() - 1, 'and leaves no transaction open'); // RefreshDatabase holds one

        $done = $this->kubo('kubo:curriculum', ['curriculum' => 'gambia-mathematics', '--apply' => true, '--digest' => $preview['digest'], '--by' => 'agent', '--approval' => 'ask-3']);
        $this->assertSame(0, $done['code']);
        $this->assertSame(72, Skill::count());
        $receipt = OperationReceipt::findOrFail($done['receipt']);
        $this->assertSame(['kolibri.curriculum', 'agent', 'ask-3'], [$receipt->operation, $receipt->actor, $receipt->approval]);

        $this->assertSame([], $this->kubo('kubo:curriculum', ['curriculum' => 'gambia-mathematics'])['preview']['changes']);

        // Set one item aside and remove another at school: a second install would
        // undo both, and the preview says so.
        [$first, $second] = DB::table('skill_content')->orderBy('skill_id')->orderBy('curriculum_map_id')->limit(2)->get()->all();
        DB::table('skill_content')->where(['skill_id' => $first->skill_id, 'curriculum_map_id' => $first->curriculum_map_id])->update(['approved' => false]);
        DB::table('skill_content')->where(['skill_id' => $second->skill_id, 'curriculum_map_id' => $second->curriculum_map_id])->delete();
        $again = $this->kubo('kubo:curriculum', ['curriculum' => 'gambia-mathematics'])['preview'];
        $this->assertSame([1, 1], [$again['counts']['shown_again'], $again['counts']['put_back']]);
        $this->assertStringContainsString('1 item set aside at school would be shown to pupils again', implode("\n", $again['changes']));
        $this->assertStringContainsString('1 item removed from a skill at school would be put back', implode("\n", $again['changes']));
    }

    #[Test]
    public function an_unknown_curriculum_or_a_stale_digest_is_refused(): void
    {
        $this->assertStringContainsString('No bundled curriculum "algebra"', $this->kubo('kubo:curriculum', ['curriculum' => 'algebra'])['error']);

        $stale = $this->kubo('kubo:curriculum', ['curriculum' => 'gambia-mathematics', '--apply' => true, '--digest' => str_repeat('0', 64)]);
        $this->assertSame(1, $stale['code']);
        $this->assertStringContainsString('digest differs', $stale['error']);
        $this->assertSame(0, Skill::count());
    }

    // ---- kubo:mapping ------------------------------------------------------------------

    /** Two skills of Grade 1: Counting with an exercise and a video, Adding with nothing. */
    private function skills(): array
    {
        $grade = Grade::where('name', 'Grade 1')->firstOrFail();
        $counting = Skill::create(['school_id' => $this->school->id, 'subject_id' => $this->math->id, 'grade_id' => $grade->id, 'name' => 'Counting', 'level' => 1]);
        $adding = Skill::create(['school_id' => $this->school->id, 'subject_id' => $this->math->id, 'grade_id' => $grade->id, 'name' => 'Adding', 'level' => 2]);
        foreach ([['exercise', 'practice', 'Count to ten'], ['video', 'teach', 'Counting song']] as $i => [$kind, $role, $title]) {
            $map = CurriculumMap::create(['school_id' => $this->school->id, 'subject_id' => $this->math->id, 'kolibri_channel_id' => str_repeat('c', 32),
                'kolibri_node_id' => str_repeat((string) ($i + 1), 32), 'content_kind' => $kind, 'title' => $title, 'display_order' => $i]);
            DB::table('skill_content')->insert(['skill_id' => $counting->id, 'curriculum_map_id' => $map->id, 'role' => $role, 'approved' => true]);
        }
        $this->nodes[str_repeat('a', 32)] = ['id' => str_repeat('a', 32), 'kind' => 'exercise', 'title' => 'Add within five', 'channel_id' => str_repeat('c', 32), 'content_id' => str_repeat('d', 32)];
        $this->nodes[str_repeat('b', 32)] = ['id' => str_repeat('b', 32), 'kind' => 'document', 'title' => 'Adding worksheet', 'channel_id' => str_repeat('c', 32), 'content_id' => str_repeat('e', 32)];

        return [$counting, $adding];
    }

    private function export(): array
    {
        Artisan::call('kubo:mapping', ['--subject' => 'mathematics', '--grade' => 'Grade 1']);

        return json_decode(Artisan::output(), true);
    }

    private function preview(array $file): array
    {
        file_put_contents($this->file, json_encode($file));

        return $this->kubo('kubo:mapping', ['file' => $this->file]);
    }

    #[Test]
    public function the_export_lists_every_skill_with_its_content_and_reads_back(): void
    {
        [$counting, $adding] = $this->skills();
        $file = $this->export();

        $this->assertSame(['Mathematics', 'Grade 1'], [$file['subject'], $file['grade']]);
        $this->assertSame(['Counting', 'Adding'], array_column($file['skills'], 'name'));
        $this->assertSame([], $file['skills'][1]['content'], 'a skill without content is a visible gap');
        $this->assertSame(['node' => str_repeat('1', 32), 'kind' => 'exercise', 'title' => 'Count to ten', 'shown' => true, 'note' => null], $file['skills'][0]['content'][0]);
        $this->assertSame([], $this->preview($file)['preview']['changes']);

        $overview = $this->kubo('kubo:mapping')['subjects'];
        $this->assertSame([['subject' => 'Mathematics', 'grade' => 'Grade 1', 'skills' => 2, 'with_content' => 1]], $overview);
    }

    #[Test]
    public function content_is_added_removed_set_aside_and_noted_with_a_receipt(): void
    {
        [$counting, $adding] = $this->skills();
        $this->assertSame([['node' => str_repeat('a', 32), 'kind' => 'exercise', 'title' => 'Add within five']],
            $this->kubo('kubo:mapping', ['--search' => 'add'])['results'], 'search finds exercises and videos only');

        $file = $this->export();
        $file['skills'][0]['content'][0]['shown'] = false;
        $file['skills'][0]['content'][0]['note'] = 'Too hard for Grade 1';
        unset($file['skills'][0]['content'][1]);
        $file['skills'][0]['content'] = array_values($file['skills'][0]['content']);
        $file['skills'][1]['content'] = [['node' => str_repeat('A', 32)]];

        $preview = $this->preview($file)['preview'];
        $this->assertSame([
            'Counting: set "Count to ten" aside, no longer shown to pupils',
            'Counting: remove video "Counting song"',
            'Adding: add exercise "Add within five"',
            'Note on "Count to ten": "Too hard for Grade 1"',
        ], $preview['changes']);

        $code = Artisan::call('kubo:mapping', ['file' => $this->file, '--apply' => true, '--digest' => $preview['digest'], '--by' => 'agent']);
        $this->assertSame(0, $code, Artisan::output());
        $added = CurriculumMap::where('kolibri_node_id', str_repeat('a', 32))->firstOrFail();
        $this->assertSame(['exercise', 'Add within five', str_repeat('d', 32)], [$added->content_kind, $added->title, $added->kolibri_content_id]);
        $this->assertSame('practice', DB::table('skill_content')->where(['skill_id' => $adding->id, 'curriculum_map_id' => $added->id])->value('role'));
        $this->assertSame(1, DB::table('skill_content')->where('skill_id', $counting->id)->count());
        $this->assertFalse((bool) DB::table('skill_content')->where('skill_id', $counting->id)->value('approved'));
        $this->assertSame(1, CurriculumMap::where('title', 'Counting song')->count(), 'removing from a skill keeps the item, as the screen does');
        $this->assertSame(1, OperationReceipt::where('operation', 'kolibri.mapping')->count());

        $this->assertSame([], $this->preview($this->export())['preview']['changes']);
    }

    #[Test]
    public function unknown_items_other_kinds_and_strange_skills_are_refused(): void
    {
        [$counting] = $this->skills();
        $file = $this->export();

        $file['skills'][1]['content'] = [['node' => str_repeat('f', 32)]];
        $this->assertStringContainsString('Kolibri does not know '.str_repeat('f', 32), $this->preview($file)['error']);

        $file['skills'][1]['content'] = [['node' => str_repeat('b', 32)]];
        $this->assertStringContainsString('is a document in Kolibri; skills take exercises and videos', $this->preview($file)['error']);

        $file['skills'][1]['content'] = [['node' => str_repeat('1', 32), 'note' => 'One'], ];
        $file['skills'][0]['content'][0]['note'] = 'Two';
        $this->assertStringContainsString('has two different notes', $this->preview($file)['error']);

        $other = Skill::create(['school_id' => $this->school->id, 'subject_id' => Subject::create(['name' => 'English', 'school_id' => $this->school->id])->id, 'name' => 'Reading']);
        $this->assertStringContainsString("No skill #{$other->id} in Mathematics Grade 1", $this->preview(['subject' => 'Mathematics', 'grade' => 'Grade 1', 'skills' => [['id' => $other->id, 'content' => []]]])['error']);

        $this->assertSame(2, DB::table('skill_content')->where('skill_id', $counting->id)->count());
    }
}
