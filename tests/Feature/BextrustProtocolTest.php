<?php

namespace Tests\Feature;

use App\Bextrust\Kinds\ClassImport;
use App\Bextrust\Problem;
use App\Bextrust\Protocol;
use App\Bextrust\System;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Student;
use App\Support\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** KUBO speaks the Bextrust Action Protocol (bextrust/0) for class lists. */
class BextrustProtocolTest extends TestCase
{
    use RefreshDatabase;

    private Offering $offering;

    private System $system;

    private string $file = 'protocol-test.csv';

    public function setUp(): void
    {
        parent::setUp();
        Server::fake('rpi-kubo-test');
        School::factory()->create();
        $this->offering = Offering::factory()->create([
            'schoolyear_id' => $this->schoolyear->id,
            'grade_id' => Grade::factory()->create(['name' => 'Grade 1'])->id,
            'name' => 'A',
        ]);
        @mkdir(ClassImport::folder(), 0775, true);
        $this->list("first name,last name,gender,birth date\nSait,Camara,m,2020-03-01\nOumie,Gaye,f,2020-05-17\nBakary,Jaw,m,\n");
        $this->system = new System;
    }

    protected function tearDown(): void
    {
        @unlink(ClassImport::folder().'/'.$this->file);
        Server::fake(null);
        parent::tearDown();
    }

    private function list(string $csv): void
    {
        file_put_contents(ClassImport::folder().'/'.$this->file, $csv);
    }

    private function preview(array $input = []): array
    {
        return $this->system->preview(Protocol::decode(Protocol::encode([
            'kind' => 'kubo.class_import',
            'input' => $input + ['grade' => 'Grade 1', 'class' => 'A', 'file' => $this->file],
        ])));
    }

    private function apply(array $effect): array
    {
        return $this->system->apply(Protocol::decode(Protocol::encode([
            'effect' => $effect, 'approval' => ['id' => 'ask_1', 'by' => 'school#head'], 'agent' => 'did:web:example#agent',
        ])));
    }

    private function problem(callable $f): Problem
    {
        try {
            $f();
        } catch (Problem $p) {
            return $p;
        }
        $this->fail('no problem');
    }

    public function test_the_digest_matches_the_protocol_vectors(): void
    {
        $file = json_decode(file_get_contents(base_path('tests/fixtures/bextrust-vectors.json')));
        foreach ($file->vectors as $v) {
            if (isset($v->canonical)) {
                $this->assertSame($v->canonical, Protocol::canonical($v->effect), $v->description);
                $this->assertSame($v->digest, Protocol::digest($v->effect), $v->description);
            } else {
                $this->assertSame('invalid-input', $this->problem(fn () => Protocol::digest($v->effect))->problem, $v->description);
            }
        }
    }

    public function test_describe_names_both_kinds_over_the_command_line(): void
    {
        $this->assertSame(0, Artisan::call('bextrust', ['call' => 'describe']));
        $d = json_decode(Artisan::output(), true);

        $this->assertSame('bextrust/0', $d['protocol']);
        $this->assertSame('kubo', $d['system']);
        $this->assertMatchesRegularExpression('/^sha-256:[0-9a-f]{64}$/', $d['version']);
        $this->assertSame(['kubo.class_list', 'kubo.class_import'], array_column($d['kinds'], 'kind'));
    }

    public function test_preview_says_what_happens_without_names_and_writes_nothing(): void
    {
        $before = [Student::count(), $this->system->state()];
        $e = $this->preview();

        $this->assertSame('Import 3 pupils into Grade 1 A (1 girl, 2 boys).', $e['says']);
        $this->assertSame(['added' => 3, 'skipped' => 0], $e['result']);
        $this->assertSame([
            'fields' => ['first_name', 'last_name', 'birth_date'],
            'source' => 'sha-256:'.hash_file('sha256', ClassImport::folder().'/'.$this->file),
            'where' => 'the class list protocol-test.csv on rpi-kubo-test',
        ], $e['withheld']);
        $this->assertSame(['pupils' => 0], $e['changes'][0]['before']);
        $this->assertCount(4, $e['changes']);
        $this->assertSame(Protocol::digest($e), $e['digest']);
        foreach (['Sait', 'Camara', 'Oumie', 'Gaye', 'Bakary', 'Jaw'] as $name) {
            $this->assertStringNotContainsString($name, Protocol::encode($e));
        }
        $this->assertSame($before, [Student::count(), $this->system->state()]);
    }

    public function test_apply_imports_once_and_keeps_who(): void
    {
        $e = $this->preview();
        $r = $this->apply($e);

        $this->assertSame($e['digest'], $r['effect']);
        $this->assertSame(['id' => 'ask_1', 'by' => 'school#head'], $r['approval']);
        $this->assertSame(3, Enrollment::where('offering_id', $this->offering->id)->count());
        $receipt = OperationReceipt::sole();
        $this->assertSame(['kubo.class_import', 'school#head', 'ask_1', 'did:web:example#agent'], [$receipt->operation, $receipt->actor, $receipt->approval, $receipt->agent]);
        $this->assertStringNotContainsString('Camara', json_encode($receipt->effect));

        $again = $this->apply($e);
        $this->assertTrue($again['already']);
        $this->assertSame(3, Enrollment::where('offering_id', $this->offering->id)->count());
        $this->assertSame(1, OperationReceipt::count());
    }

    public function test_a_changed_says_is_tampered_and_writes_nothing(): void
    {
        $e = $this->preview();
        $e['says'] = 'Import 1 pupil into Grade 1 A.';

        $this->assertSame('tampered', $this->problem(fn () => $this->apply($e))->problem);
        $this->assertSame(0, Enrollment::count());
    }

    public function test_a_class_that_changed_since_the_preview_is_refused(): void
    {
        $e = $this->preview();
        $this->list("Awa,Ceesay,f,\n");
        $this->apply($this->preview());
        $this->list("first name,last name,gender,birth date\nSait,Camara,m,2020-03-01\nOumie,Gaye,f,2020-05-17\nBakary,Jaw,m,\n");

        $p = $this->problem(fn () => $this->apply($e));
        $this->assertSame('changed', $p->problem);
        $this->assertSame('The class has 1 pupil now, not 0. Preview again.', $p->detail);
        $this->assertSame(1, Enrollment::count());
    }

    public function test_a_list_with_errors_is_refused_at_preview(): void
    {
        $this->list("Sait,,m\n");
        $p = $this->problem(fn () => $this->preview());

        $this->assertSame(['refused', 'class-list-valid'], [$p->problem, $p->rule]);
        $this->assertStringContainsString('line 1: first and last name are both required', $p->detail);
    }

    public function test_a_file_outside_the_class_lists_folder_is_refused(): void
    {
        $this->assertSame('invalid-input', $this->problem(fn () => $this->preview(['file' => '../../.env']))->problem);
        $this->assertSame('invalid-input', $this->problem(fn () => $this->preview(['extra' => 'x']))->problem);
        $this->assertSame('unknown-kind', $this->problem(fn () => $this->system->preview(Protocol::decode('{"kind":"kubo.nope","input":{}}')))->problem);
    }

    public function test_the_class_list_read_counts_pupils(): void
    {
        $e = $this->system->preview(Protocol::decode('{"kind":"kubo.class_list","input":{}}'));

        $this->assertSame([], $e['changes']);
        $this->assertSame([['class' => 'Grade 1 A', 'pupils' => 0]], $e['result']['classes']);
        $this->assertSame(Protocol::digest(Protocol::decode(Protocol::encode($e))), $e['digest']);
    }
}
