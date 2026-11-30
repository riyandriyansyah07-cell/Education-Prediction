<?php

namespace Tests\Feature;

use App\Models\StudentSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SelfRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_mahasiswa_bisa_daftar_mandiri_dan_langsung_masuk(): void
    {
        $res = $this->post(route('register.store'), [
            'name' => 'Budi Santoso',
            'username' => '2303045099',
            'program_studi' => 'Teknik Informatika',
            'email' => 'budi.santoso@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ]);

        $res->assertRedirect(route('beranda'));
        $this->assertAuthenticated();

        $user = User::where('username', '2303045099')->firstOrFail();
        $this->assertSame(User::ROLE_STUDENT, $user->role);
        $this->assertSame('Teknik Informatika', $user->program_studi);
        $this->assertNotEmpty($user->student_ref);
        $this->assertTrue(StudentSetting::where('student_ref', $user->student_ref)->exists());
    }

    public function test_daftar_mandiri_tidak_bisa_eskalasi_peran_menjadi_admin(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Coba Admin',
            'username' => '2303045098',
            'program_studi' => 'Sistem dan Teknologi Informasi',
            'email' => 'coba.admin@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'role' => 'admin',
        ])->assertRedirect(route('beranda'));

        $user = User::where('username', '2303045098')->firstOrFail();
        $this->assertSame(User::ROLE_STUDENT, $user->role);
    }

    public function test_daftar_mandiri_menolak_nim_dan_email_duplikat(): void
    {
        User::create([
            'name' => 'Sudah Ada',
            'username' => '2303045097',
            'email' => 'sudah.ada@uhamka.ac.id',
            'password' => 'rahasia123',
            'role' => User::ROLE_STUDENT,
            'is_active' => true,
        ]);

        $this->post(route('register.store'), [
            'name' => 'Duplikat',
            'username' => '2303045097',
            'program_studi' => 'Teknik Elektro',
            'email' => 'sudah.ada@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertSessionHasErrors(['username', 'email']);

        $this->assertGuest();
    }

    public function test_pengguna_bisa_masuk_dengan_nim_maupun_email(): void
    {
        $user = User::create([
            'name' => 'Siti Aminah',
            'username' => '2303045096',
            'email' => 'siti.aminah@uhamka.ac.id',
            'password' => 'rahasia123',
            'role' => User::ROLE_STUDENT,
            'is_active' => true,
        ]);

        $this->post(route('login.store'), [
            'username' => 'siti.aminah@uhamka.ac.id',
            'password' => 'rahasia123',
        ])->assertRedirect(route('beranda'));

        $this->assertAuthenticatedAs($user);
    }
}
