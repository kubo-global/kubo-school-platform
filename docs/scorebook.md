# Scorebook

Where teachers enter marks, and where a class's results come from.

## Finding a class

The scorebook opens on the classes of the current school year; a switcher reaches earlier
years. Headmasters and assistant coordinators see every class, teachers their own. A class page
has tabs for tests and exams, the National Assessment Test, positions, attendance and preparing
the reports.

## Periods

A school chooses how a term is split in the scorebook (`scorebook_period_mode`):

| Mode | Periods in a term | Marks |
|---|---|---|
| `months` (default) | Every calendar month. The teacher says whether it is a Test or an Exam. | Out of 100, below 40 is a fail |
| `tests` | Test 1, Test 2 and the Exam | Tests out of 25, the exam out of 75, no fail colour |

In `tests` mode, Test 1 is stored in the first month of the term, Test 2 in the second and the
Exam in the last (`Term::testsBucketMonths()`). Marks in another month, for example from before
the school changed mode, stay reachable under that month's name.

## Entering marks

One grid holds a class for one period: pupils down, subjects across. It saves by itself shortly
after each change, and says so when a mark could not be saved.

- **Absent is not empty.** An empty cell is left out of the average; an absence counts as 0. The
  *Prepare reports* page lists empty cells and can turn them into absences.
- **Who may enter.** A teacher writes only in classes they are attached to. A teacher who is
  assigned particular subjects in a class writes only in those.
- **Closed terms.** A term closes on its end date, or earlier by hand. After that only a
  headmaster or admin can change its marks.

## The term total

A subject's term mark is its tests and exam by weight (25% and 75% by default), or the exam alone
when the school's `term_mark` setting says so. See [reports](reports.md) for totals and positions.

## In the code

- `ScorebookController`: the class list, the class page and positions
- `TermResultController`: the grid and the documents of a period or a term
- `AssessmentController`: the step-by-step screens for a single assessment
- `Assessment`, `AssessmentScore`, `AssessmentType`: a test or exam, a pupil's mark, and its weight
