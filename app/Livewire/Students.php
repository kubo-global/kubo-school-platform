<?php

namespace App\Livewire;

use App\Models\Schoolyear;
use Livewire\WithPagination;
use Livewire\Component;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class Students extends Component
{
    use WithPagination;
    public $search;

    // Only the pupils whose sex or birth date is not recorded: the ones the
    // readiness list counts, so they can be found without opening every pupil.
    // Filling those in is the office's work, so the headmaster and admin have
    // the filter; a teacher's list stays as it is.
    #[Url(except: false)]
    public bool $missing = false;

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingMissing()
    {
        $this->resetPage();
    }

    /** Pupils without a sex or a birth date on their profile (or without a profile). */
    public static function lacksDetails($query)
    {
        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')
              ->from('profiles')
              ->whereColumn('profiles.user_id', 'users.id')
              ->whereNotNull('profiles.gender')->where('profiles.gender', '!=', '')
              ->whereNotNull('profiles.birth_date');
        });
    }

    public function render()
    {
        $search = '%' . $this->search . '%';
        $schoolyear = Schoolyear::latest();
        $students = $this->fetchStudentsFor($schoolyear, Auth::user());
        $office = Auth::user()->hasAnyRole(['headmaster', 'admin']);
        $missing = $office && $this->missing;
        $missingCount = $office ? self::lacksDetails(clone $students)->count() : 0;
        if ($missing) {
            self::lacksDetails($students);
        }

        return view('livewire.students', [
            'students' => $students->where(function ($query) use ($search) {
                $query->where('first_name', 'LIKE', $search)
                      ->orWhere('last_name', 'LIKE', $search);
            })->paginate(10),
            'schoolyear' => $schoolyear,
            'missingCount' => $missingCount,
            'missingOn' => $missing,
        ]);
    }

    public function show(Student $student)
    {
        return redirect()->route('students.show', $student);
    }

    public function fetchStudentsFor(Schoolyear $schoolyear, User $loggedInUser)
    {
        $students = Student::listing()->enrolledIn($schoolyear)->orderBy('grade_id', 'asc');
        
        $unfilteredStudents = clone $students;
        $nrOfStudents = $students->withTeacher($loggedInUser)->count();

        if ($nrOfStudents > 0) {
            return $students->withTeacher($loggedInUser);
        }

        return $unfilteredStudents;
    }
}
