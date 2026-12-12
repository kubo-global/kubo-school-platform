<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class School extends Model
{
    use HasFactory;

    public function configs()
    {
        return $this->hasMany(SchoolConfig::class);
    }

    public function assessmentTypes()
    {
        return $this->hasMany(AssessmentType::class)->orderBy('display_order');
    }

    public function gradingScales()
    {
        return $this->hasMany(GradingScale::class)->orderBy('display_order');
    }

    /**
     * Whether a subject's term mark is the exam alone. Some schools test every
     * month and analyse each test, but only the exam reaches the report book:
     * the tests stay in the term (they are still entered and analysed per test)
     * and simply do not count toward the term mark, total or position.
     */
    public function termMarkIsExamOnly(): bool
    {
        return $this->config(SchoolConfig::TERM_MARK, 'weighted') === 'exam';
    }

    /**
     * The assessment types a subject's term mark is made of: every weighted type
     * (Test and Exam), or only the exam when the term mark is the exam alone.
     * The exam is the type named Exam, else the heaviest weighted type.
     */
    public function termMarkTypes()
    {
        $weighted = $this->assessmentTypes->where('weight', '>', 0)->values();
        if (! $this->termMarkIsExamOnly() || $weighted->isEmpty()) {
            return $weighted;
        }

        $exam = $weighted->firstWhere('name', 'Exam') ?? $weighted->sortByDesc('weight')->first();

        return collect([$exam]);
    }

    public function config(string $key, $default = null)
    {
        $config = $this->configs()->where('key', $key)->first();

        return $config ? $config->value : $default;
    }
}
