# National Assessment Test (NAT)

The NAT is a yearly test by WAEC in The Gambia. Every pupil in Grades 3, 5 and 8 sits it. It
measures standards and does not decide whether a pupil moves up.

KUBO keeps the marks and prints the two documents schools otherwise make by hand: the **scores
listing** (pupils by subjects) and the **analysis** (results per subject for boys, girls and all,
with bar charts).

## Set up per school year

The ministry can change the grades, subjects or maximum marks from one year to the next, so each
school year has its own configuration:

- whether the NAT runs, and what it is called
- which grades sit it, and in which subjects
- the maximum mark per subject

The setup wizard fills this in for a school in The Gambia, and a new school year starts with a copy
of last year's. There is no page to change it yet. Another country, or a school that adds Grade 8,
needs a different configuration and no change in the code.

The usual subjects in The Gambia:

| Grade | Subjects |
|---|---|
| 3 | English, Mathematics, Integrated Studies |
| 5 | English, Mathematics, Science, Social and Environmental Studies |

## How results are counted

| Band | Mark |
|---|---|
| Fail | below 40 |
| Pass | 40 or more, mastery included |
| Mastery | 80 or more |

- The limits come from the school's grading scale for the NAT (`purpose = 'nat'`); 40 and 80 are
  the defaults.
- An absent pupil is printed as `A` and left out of every percentage and average. The listing can
  also leave out pupils who missed every subject.
- A pupil whose gender is not filled in counts under *All*, but not under *Male* or *Female*.
- The year on the documents is the later year of the school year: 2023-2024 is NAT 2024.

The NAT belongs to a school year and not to a term, so it never counts in term reports.

## In the code

- `NatConfig` and `NatConfigSubject`: the configuration of a school year
- `app/Domain/Nat/NatAnalysis.php`: the counting
- `NatReportController` and `resources/views/print/nat/`: the documents. DomPDF runs no
  JavaScript, so the charts are drawn without it.
- `tests/Feature/NatAnalysisTest.php`
