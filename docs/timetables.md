# Timetables

A weekly timetable per class, on screen and as a printed page.

- **Periods are the same for the whole school.** Settings → Timetable holds the ordered list of
  lessons and breaks, with times if the school wants them. They are the rows of every timetable.
- **A lesson is one cell**: a class, a day (Monday to Friday) and a period, with a subject and, if
  known, a teacher. A class has at most one lesson per day and period.
- **Editing.** Headmasters, admins and assistant coordinators can edit; teachers can look. Saving
  replaces the whole grid, and a cleared cell removes the lesson.
- **Subjects** come from what the class takes that term (`subject_term_offering`), **teachers**
  from the class. The `offering_subjects` table is no longer used.
- **Instructional hours** take their expected hours from the timetable.

## In the code

- `TimetableController`, `InstructionalHoursController`
- `Period` and `Lesson`
- `resources/views/pages/scorebook/timetable.blade.php` and `resources/views/print/timetable.blade.php`
- `tests/Feature/TimetableTest.php`
