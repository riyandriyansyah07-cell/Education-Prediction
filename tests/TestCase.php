<?php

namespace Tests;

use App\Models\Consent;
use App\Models\StudentSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    //

    /** Mahasiswa memberi izin kepada DPA yang ditetapkan untuknya. */
    protected function grantDpaConsent(User $student): User
    {
        Consent::updateOrCreate(
            ['student_ref' => $student->student_ref, 'dpa_id' => $student->dpa_id],
            ['granted' => true, 'changed_at' => now()]
        );

        return $student;
    }

    /** Mahasiswa mengizinkan ringkasan angkanya dikirim ke layanan AI eksternal. */
    protected function allowExternalAi(User $student): User
    {
        StudentSetting::updateOrCreate(['student_ref' => $student->student_ref], ['allow_external_ai' => true]);

        return $student;
    }
}
