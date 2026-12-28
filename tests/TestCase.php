<?php

namespace Tests;

use App\Models\StudentSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    //

    /** Mahasiswa mengizinkan ringkasan angkanya dikirim ke layanan AI eksternal. */
    protected function allowExternalAi(User $student): User
    {
        StudentSetting::updateOrCreate(['student_ref' => $student->student_ref], ['allow_external_ai' => true]);

        return $student;
    }
}
