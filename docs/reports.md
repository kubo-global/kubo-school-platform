# Reports, totals and positions

## Two kinds of report

A school chooses its report in Settings (`report_type`):

- **`term`** (default): one page per pupil per term. `term_card_layout` picks the printed layout.
- **`book`**: the report book, one grid per pupil for the whole year. It suits schools that keep a
  pre-printed booklet, with months and exams as rows and subjects as columns.

Both can be printed for one pupil or a whole class.

## The report book

KUBO fills in the Exam row of each term, with the total and the position. The rows of the months
stay blank to fill in by hand, as do letter marks such as conduct. It can also be printed
completely blank. Attendance fills *Time present* and *Time absent*. The grade key is the school's
own, from Settings.

The months under each term are fixed: October and November, January and February, April to June
(`ReportFiles::TERM_MONTHS`).

## Total and position

- A pupil's **total** adds the term marks of the subjects that count. A subject with *does not
  count toward total* (`subjects.counts_toward_total`) stays on the report but is left out of the
  total, the average and the position.
- **Position** ranks a class by that total. Pupils with the same total share a place. A pupil who
  did not sit is neither ranked nor counted.
- `PositionService` is the only place that ranks, so the positions page, the term report and the
  report book always agree.

## In the code

- `app/Domain/Reporting/Repositories/`: the marks of one pupil, or of a class
- `app/Domain/Reporting/Services/PositionService.php`: the ranking
- `app/Domain/Reporting/Services/ReportFiles.php`: puts the documents together
- `resources/views/print/`: the printed pages, made with DomPDF
