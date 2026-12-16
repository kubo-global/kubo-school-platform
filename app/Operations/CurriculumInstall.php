<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Subject;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KuboKolibri\Services\CurriculumInstaller;
use RuntimeException;

/**
 * Installing a bundled curriculum (kubo-kolibri's resources/curricula: the skill
 * graph and the Kolibri content mapped to it), the same as Settings does it,
 * with a preview, a digest and a receipt.
 *
 *   available()                    the bundled curricula and how far each is installed
 *   preview($slug)                 the install as a dry run, in counts, and a digest
 *   apply($slug, $digest, …)       exactly that install, with a receipt
 *
 * The installer itself is kubo-kolibri's CurriculumInstaller, unchanged.
 */
class CurriculumInstall
{
    public const OPERATION = 'kolibri.curriculum';

    public function __construct(private CurriculumInstaller $installer) {}

    public function available(): array
    {
        return $this->installer->available();
    }

    /** @return array{curriculum: string, name: string, changes: list<string>, counts: array<string, int>, digest: string} */
    public function preview(string $slug): array
    {
        $data = $this->load($slug);
        [$resets, $restored] = $this->undone($data);
        $level = DB::transactionLevel();
        try {
            $stats = $this->installer->install($data, true);
        } finally {
            // The installer opens its own transaction; if it threw halfway, close it.
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
        }

        $changes = [];
        $n = $stats['created'] + $stats['updated'];
        if ($n > 0) {
            $changes[] = "{$data['name']}: {$stats['created']} skills and content items added, {$stats['updated']} updated, {$stats['unchanged']} already in place";
            $changes[] = "Its {$stats['edges']} prerequisite links and {$stats['links']} links from skill to content are set; links added at school stay";
        }
        if ($restored) {
            $changes[] = "{$restored} ".($restored === 1 ? 'item' : 'items').' removed from a skill at school would be put back, because the curriculum has '.($restored === 1 ? 'it' : 'them');
        }
        if ($resets) {
            $changes[] = "{$resets} ".($resets === 1 ? 'item' : 'items').' set aside at school would be shown to pupils again, because the curriculum shows '.($resets === 1 ? 'it' : 'them');
        }

        return [
            'curriculum' => $slug,
            'name' => $data['name'] ?? $slug,
            'changes' => $changes,
            'counts' => $stats + ['shown_again' => $resets, 'put_back' => $restored],
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $slug, hash('sha256', json_encode($data)), $stats, $resets, $restored])),
        ];
    }

    public function apply(string $slug, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($slug);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The curriculum or the school is not what the preview showed (digest differs). Preview again.');
        }

        // The installer's own transaction nests inside this one, so the install
        // and its receipt are written together or not at all.
        return DB::transaction(function () use ($slug, $effect, $actor, $approval) {
            $this->installer->install($this->load($slug));

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    private function load(string $slug): array
    {
        $data = $this->installer->load($slug);
        if (! $data) {
            throw new InvalidArgumentException("No bundled curriculum \"{$slug}\". The curricula are ".(implode(', ', array_keys($this->available())) ?: 'none').'.');
        }

        return $data;
    }

    /**
     * What the install would undo of the work done at school: links set aside
     * (approved false) that the curriculum shows, and links removed from a skill
     * that the curriculum has. The installer itself keeps everything else.
     *
     * @return array{0: int, 1: int}
     */
    private function undone(array $data): array
    {
        $school = School::first();
        $subject = Subject::where('name', $data['subject'] ?? '')->first();
        if (! $school || ! $subject) {
            return [0, 0];
        }
        $skills = [];
        foreach ($data['skills'] ?? [] as $s) {
            $skills[$s['ref']] = $s;
        }
        $nodes = [];
        foreach ($data['maps'] ?? [] as $m) {
            $nodes[$m['ref']] = $m['node_id'];
        }
        $grades = \App\Models\Grade::pluck('id', 'name');
        $shown = 0;
        $back = 0;
        foreach ($data['skill_content'] ?? [] as $link) {
            $s = $skills[$link['skill']] ?? null;
            if (! $s || ! isset($nodes[$link['map']], $grades[$s['grade']])) {
                continue;
            }
            $skillId = DB::table('skills')->where(['school_id' => $school->id, 'subject_id' => $subject->id, 'grade_id' => $grades[$s['grade']], 'name' => $s['name']])->value('id');
            $mapId = DB::table('curriculum_maps')->where(['school_id' => $school->id, 'subject_id' => $subject->id, 'kolibri_node_id' => $nodes[$link['map']]])->value('id');
            if (! $skillId || ! $mapId) {
                continue; // new to this school: counted as added
            }
            $approved = DB::table('skill_content')->where(['skill_id' => $skillId, 'curriculum_map_id' => $mapId])->value('approved');
            if ($approved === null) {
                $back++;
            } elseif (! $approved && $link['approved']) {
                $shown++;
            }
        }

        return [$shown, $back];
    }
}
