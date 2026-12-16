<?php

namespace App\Operations;

use App\Domain\Learning\Models\Skill;
use App\Models\Grade;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Subject;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KuboKolibri\Client\KolibriClient;
use KuboKolibri\Models\CurriculumMap;
use RuntimeException;

/**
 * Which Kolibri content teaches which skill, as one file per subject (or grade):
 * the same as the exercise and video mapper screen, for an agent or a script.
 *
 *   overview()                     subjects with skills, per grade: how many skills have content
 *   export($subject, $grade)       the skills in teaching order, each with its content
 *   search($words)                 Kolibri exercises and videos, to find an id; reads only
 *   preview($file)                 every change in words, and a digest; writes nothing
 *   apply($file, $digest, …)       exactly that preview, with a receipt
 *
 * A skill the file leaves out stays as it is; a skill it has gets exactly the
 * content listed. An item is named by its Kolibri id ("node"); its title and kind
 * come from Kolibri, so a new one must be known to this school's Kolibri. "shown":
 * false sets an item aside (kept against the skill, not shown to pupils), and its
 * "note" says why. A note belongs to the item, wherever it is used.
 */
class ContentMapping
{
    public const OPERATION = 'kolibri.mapping';

    /** The kinds the mapper screen attaches: exercises to practise, videos to teach. */
    public const KINDS = ['exercise', 'video'];

    private School $school;

    public function __construct(private KolibriClient $kolibri)
    {
        $this->school = School::first() ?? throw new RuntimeException('There is no school yet. Install KUBO first.');
    }

    // ---- Reading ---------------------------------------------------------------------

    /** @return list<array{subject: string, grade: ?string, skills: int, with_content: int}> */
    public function overview(): array
    {
        $out = [];
        $rows = Skill::where('school_id', $this->school->id)
            ->withCount(['content as shown_count' => fn ($q) => $q->where('skill_content.approved', true)])
            ->get()->groupBy(fn ($s) => $s->subject_id.'|'.$s->grade_id);
        $subjects = Subject::pluck('name', 'id');
        $grades = Grade::pluck('name', 'id');
        foreach ($rows as $group) {
            $s = $group->first();
            $out[] = ['subject' => $subjects[$s->subject_id] ?? "#{$s->subject_id}", 'grade' => $s->grade_id ? ($grades[$s->grade_id] ?? null) : null,
                'skills' => $group->count(), 'with_content' => $group->where('shown_count', '>', 0)->count()];
        }
        usort($out, fn ($a, $b) => [$a['subject'], Grade::sortKey($a['grade'])] <=> [$b['subject'], Grade::sortKey($b['grade'])]);

        return $out;
    }

    public function export(string $subject, ?string $grade = null): array
    {
        [$subjectRow, $gradeRow] = $this->scope($subject, $grade);
        $grades = Grade::pluck('name', 'id');

        return [
            'subject' => $subjectRow->name,
            'grade' => $gradeRow?->name,
            'skills' => $this->skills($subjectRow->id, $gradeRow?->id)->map(fn ($s) => [
                'id' => $s->id,
                'grade' => $s->grade_id ? ($grades[$s->grade_id] ?? null) : null,
                'name' => $s->name,
                'content' => $this->contentOf($s),
            ])->values()->all(),
        ];
    }

    /** @return list<array{node: string, kind: string, title: string}> */
    public function search(string $words): array
    {
        if (mb_strlen(trim($words)) < 2) {
            throw new InvalidArgumentException('Search for at least two letters.');
        }

        return $this->kolibri->searchContent(trim($words))
            ->filter(fn ($n) => in_array($n['kind'] ?? '', self::KINDS, true) && isset($n['id']))
            ->map(fn ($n) => ['node' => $n['id'], 'kind' => $n['kind'], 'title' => $n['title'] ?? 'Untitled'])
            ->take(30)->values()->all();
    }

    // ---- Preview ---------------------------------------------------------------------

    /** @return array{subject: string, changes: list<string>, digest: string} */
    public function preview(array $file): array
    {
        $plan = $this->plan($file);

        return [
            'subject' => $plan['subject']->name,
            'changes' => $plan['changes'],
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $plan['subject']->id, $plan['now'], $plan['want'], $plan['new']])),
        ];
    }

    private function plan(array $file): array
    {
        if ($unknown = array_diff(array_keys($file), ['subject', 'grade', 'skills'])) {
            throw new InvalidArgumentException('Not a part of a mapping file: '.implode(', ', $unknown).'. The parts are subject, grade, skills.');
        }
        [$subject, $grade] = $this->scope((string) ($file['subject'] ?? ''), $file['grade'] ?? null);
        $skills = $this->skills($subject->id, $grade?->id)->keyBy('id');
        if (! is_array($file['skills'] ?? null) || ! array_is_list($file['skills'])) {
            throw new InvalidArgumentException('"skills" is a list of skills, each with its "id" and "content".');
        }

        $now = [];
        $want = [];
        $notes = [];
        foreach ($file['skills'] as $entry) {
            $id = $entry['id'] ?? null;
            $skill = is_int($id) ? $skills->get($id) : null;
            if ($skill === null) {
                throw new InvalidArgumentException('No skill #'.json_encode($id)." in {$subject->name}".($grade ? " {$grade->name}" : '').'. Export again to see the skills and their ids.');
            }
            if (isset($want[$id])) {
                throw new InvalidArgumentException("Skill #{$id} is in the file twice.");
            }
            if (! is_array($entry['content'] ?? null) || ! array_is_list($entry['content'])) {
                throw new InvalidArgumentException("The content of {$skill->name} is a list of items, each with its Kolibri \"node\".");
            }
            $items = [];
            foreach ($entry['content'] as $c) {
                $node = $c['node'] ?? null;
                if (! is_string($node) || ! preg_match('/^[0-9a-f]{32}$|^[0-9a-f-]{36}$/i', $node)) {
                    throw new InvalidArgumentException("{$skill->name}: \"node\" is a Kolibri id, as the export and --search show it.");
                }
                $node = strtolower($node);
                if (isset($items[$node])) {
                    throw new InvalidArgumentException("{$skill->name}: {$node} is listed twice.");
                }
                $note = $c['note'] ?? null;
                if ($note !== null && (! is_string($note) || mb_strlen(trim($note)) > 255)) {
                    throw new InvalidArgumentException("{$skill->name}: a note is text of at most 255 characters, or null.");
                }
                $note = $note === null || trim($note) === '' ? null : trim($note);
                if (array_key_exists($node, $notes) && $notes[$node] !== $note) {
                    throw new InvalidArgumentException("{$node} has two different notes. A note belongs to the item, wherever it is used: give it one.");
                }
                $notes[$node] = $note;
                $items[$node] = ['node' => $node, 'shown' => (bool) ($c['shown'] ?? true), 'note' => $note];
            }
            $now[$id] = $this->contentOf($skill);
            $want[$id] = array_values($items);
        }

        // Items not yet mapped anywhere in this school are looked up in Kolibri.
        $known = CurriculumMap::where('school_id', $this->school->id)->whereIn('kolibri_node_id', array_keys($notes))->get()->keyBy('kolibri_node_id');
        $new = [];
        foreach (array_keys($notes) as $node) {
            if ($known->has($node)) {
                continue;
            }
            $n = $this->kolibri->getContentNode($node);
            if (! is_array($n) || ! in_array($n['kind'] ?? '', self::KINDS, true)) {
                throw new InvalidArgumentException(is_array($n)
                    ? "{$node} is a {$n['kind']} in Kolibri; skills take exercises and videos."
                    : "Kolibri does not know {$node}, or cannot be reached. Search with --search to find an id.");
            }
            $new[$node] = ['title' => $n['title'] ?? 'Untitled', 'kind' => $n['kind'], 'channel' => (string) ($n['channel_id'] ?? ''), 'content' => $n['content_id'] ?? null];
        }
        ksort($new);

        $title = fn ($node) => '"'.($known[$node]->title ?? $new[$node]['title'] ?? $node).'"';
        $kind = fn ($node) => $known[$node]->content_kind ?? $new[$node]['kind'] ?? 'item';
        $changes = [];
        foreach ($want as $id => $items) {
            $skill = $skills[$id];
            $before = [];
            foreach ($now[$id] as $c) {
                $before[$c['node']] = $c;
            }
            foreach ($items as $c) {
                $was = $before[$c['node']] ?? null;
                if ($was === null) {
                    $changes[] = "{$skill->name}: add {$kind($c['node'])} {$title($c['node'])}".($c['shown'] ? '' : ', set aside');
                } elseif ($was['shown'] !== $c['shown']) {
                    $changes[] = "{$skill->name}: ".($c['shown'] ? "show {$title($c['node'])} to pupils again" : "set {$title($c['node'])} aside, no longer shown to pupils");
                }
            }
            foreach ($before as $node => $c) {
                if (! in_array($node, array_column($items, 'node'), true)) {
                    $changes[] = "{$skill->name}: remove {$c['kind']} \"{$c['title']}\"";
                }
            }
        }
        foreach ($notes as $node => $note) {
            $was = $known->has($node) && $known[$node]->note !== '' ? $known[$node]->note : null;
            if ($was !== $note) {
                $changes[] = "Note on {$title($node)}: ".($note === null ? 'cleared' : "\"{$note}\"");
            }
        }

        return ['subject' => $subject, 'now' => $now, 'want' => $want, 'notes' => $notes, 'new' => $new, 'changes' => $changes];
    }

    // ---- Apply -----------------------------------------------------------------------

    public function apply(array $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The mapping is not what the preview showed (digest differs). Preview again.');
        }
        $plan = $this->plan($file);

        return DB::transaction(function () use ($plan, $effect, $actor, $approval) {
            $maps = [];
            foreach ($plan['notes'] as $node => $note) {
                $map = CurriculumMap::where('school_id', $this->school->id)->where('kolibri_node_id', $node)->first();
                if ($map === null) {
                    $n = $plan['new'][$node];
                    $map = CurriculumMap::create(['school_id' => $this->school->id, 'subject_id' => $plan['subject']->id, 'kolibri_node_id' => $node,
                        'kolibri_channel_id' => $n['channel'], 'kolibri_content_id' => $n['content'], 'content_kind' => $n['kind'], 'title' => $n['title']]);
                }
                if (($map->note === '' ? null : $map->note) !== $note) {
                    $map->update(['note' => $note]);
                }
                $maps[$node] = $map;
            }
            foreach ($plan['want'] as $skillId => $items) {
                $keep = [];
                foreach ($items as $c) {
                    $map = $maps[$c['node']];
                    // As the mapper screen does: exercises are practice, videos teach.
                    DB::table('skill_content')->updateOrInsert(['skill_id' => $skillId, 'curriculum_map_id' => $map->id],
                        ['role' => $map->content_kind === 'exercise' ? 'practice' : 'teach', 'approved' => $c['shown']]);
                    $keep[] = $map->id;
                }
                DB::table('skill_content')->where('skill_id', $skillId)->whereNotIn('curriculum_map_id', $keep)->delete();
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    // ---- Helpers ---------------------------------------------------------------------

    /** @return array{0: Subject, 1: ?Grade} */
    private function scope(string $subject, mixed $grade): array
    {
        $s = Subject::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($subject))])->first();
        if ($s === null || ! Skill::where('school_id', $this->school->id)->where('subject_id', $s->id)->exists()) {
            $with = Subject::whereIn('id', Skill::where('school_id', $this->school->id)->select('subject_id'))->orderBy('name')->pluck('name');
            throw new InvalidArgumentException("No skills in a subject \"{$subject}\". Subjects with skills: ".($with->implode(', ') ?: 'none; kubo:curriculum installs a curriculum').'.');
        }
        if ($grade === null || $grade === '') {
            return [$s, null];
        }
        $g = is_string($grade) ? Grade::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($grade))])->first() : null;
        if ($g === null) {
            throw new InvalidArgumentException('No grade '.json_encode($grade).'.');
        }

        return [$s, $g];
    }

    /** The skills of a subject (and grade), in teaching order as the mapper screen shows them. */
    private function skills(int $subjectId, ?int $gradeId)
    {
        $grades = Grade::pluck('name', 'id');

        return Skill::where('school_id', $this->school->id)->where('subject_id', $subjectId)
            ->when($gradeId, fn ($q) => $q->where('grade_id', $gradeId))
            ->with(['content' => fn ($q) => $q->orderBy('display_order')->orderBy('title')])
            ->orderBy('level')->orderBy('scheduled_week')->orderBy('id')->get()
            ->sortBy(fn ($s) => Grade::sortKey($grades[$s->grade_id] ?? ''), SORT_STRING)->values();
    }

    private function contentOf(Skill $skill): array
    {
        return $skill->content->map(fn ($m) => ['node' => strtolower($m->kolibri_node_id), 'kind' => $m->content_kind, 'title' => $m->title ?? 'Untitled',
            'shown' => (bool) $m->pivot->approved, 'note' => $m->note === '' ? null : $m->note])->values()->all();
    }
}
