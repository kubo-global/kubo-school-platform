<?php

namespace Database\Seeders;

use App\Bextrust\Kinds\ClassImport;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\School;
use App\Models\Schoolyear;
use Illuminate\Database\Seeder;

/**
 * A test instance for the Bextrust Action Protocol: a school year around today with Grade 1 A,
 * and the made-up class list the kubo.class_import example names. For a test database only:
 *
 *   php artisan migrate:fresh --seed --seeder=BextrustTestInstanceSeeder
 *   bextrust protocol verify --writes -- php artisan bextrust
 */
class BextrustTestInstanceSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        School::query()->exists() || School::create(['name' => 'Test School', 'motto' => 'Test instance', 'address' => 'Nowhere', 'timezone' => 'Africa/Banjul']);
        $year = Schoolyear::current() ?? Schoolyear::create(['name' => 'Test year', 'start' => now()->subMonths(3), 'end' => now()->addMonths(9)]);
        $grade = Grade::firstOrCreate(['name' => 'Grade 1']);
        Offering::firstOrCreate(['schoolyear_id' => $year->id, 'grade_id' => $grade->id, 'name' => 'A'], ['activated' => 1]);

        @mkdir(ClassImport::folder(), 0775, true);
        file_put_contents(ClassImport::folder().'/example.csv', "first name,last name,gender,birth date\nAwa,Test,f,2020-03-01\nLamin,Test,m,2020-05-17\nFatou,Test,f,\n");
    }
}
