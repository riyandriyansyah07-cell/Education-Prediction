<?php

namespace Tests\Feature;

use App\Models\AccountTicket;
use App\Models\StudentSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SelfRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_mahasiswa_daftar_mandiri_menunggu_persetujuan_admin_lalu_bisa_login(): void
    {
        Mail::fake();

        $admin = User::create([
            'name' => 'Admin FTII',
            'username' => 'admin_test',
            'email' => 'admin@uhamka.ac.id',
            'password' => 'admin1234',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->post(route('register.store'), [
            'name' => 'Budi Santoso',
            'username' => '2303045099',
            'program_studi' => 'Teknik Informatika',
            'email' => 'budi.santoso@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $this->assertGuest();
        $user = User::where('username', '2303045099')->firstOrFail();
        $this->assertSame(User::ROLE_STUDENT, $user->role);
        $this->assertFalse((bool) $user->is_active);
        $this->assertSame('Teknik Informatika', $user->program_studi);
        $this->assertNotEmpty($user->student_ref);
        $this->assertTrue(StudentSetting::where('student_ref', $user->student_ref)->exists());

        $ticket = AccountTicket::where('username', '2303045099')->where('status', AccountTicket::STATUS_PENDING)->firstOrFail();

        // Sebelum disetujui Admin, login ditolak dengan pesan menunggu aktivasi
        $this->post(route('login.store'), [
            'username' => '2303045099',
            'password' => 'rahasia123',
        ])->assertSessionHasErrors('username');
        $this->assertGuest();

        // Admin menyetujui tiket -> akun aktif dan mahasiswa langsung bisa login pakai password sendiri
        $this->actingAs($admin)->post(route('admin.tiket.setujui', $ticket))->assertRedirect();
        $this->assertTrue((bool) $user->fresh()->is_active);

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'username' => 'budi.santoso@uhamka.ac.id',
            'password' => 'rahasia123',
        ])->assertRedirect(route('beranda'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_daftar_mandiri_tidak_bisa_eskalasi_peran_menjadi_admin(): void
    {
        Mail::fake();

        $this->post(route('register.store'), [
            'name' => 'Coba Admin',
            'username' => '2303045098',
            'program_studi' => 'Sistem dan Teknologi Informasi',
            'email' => 'coba.admin@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'role' => 'admin',
        ])->assertRedirect(route('login'));

        $user = User::where('username', '2303045098')->firstOrFail();
        $this->assertSame(User::ROLE_STUDENT, $user->role);
        $this->assertFalse((bool) $user->is_active);
    }

    public function test_hapus_tiket_pendaftaran_menunggu_ikut_menghapus_akun_nonaktif(): void
    {
        Mail::fake();

        $admin = User::create([
            'name' => 'Admin FTII',
            'username' => 'admin_hapus',
            'password' => 'admin1234',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $form = [
            'name' => 'Siti Aminah',
            'username' => '2303045097',
            'program_studi' => 'Teknik Informatika',
            'email' => 'siti.aminah@uhamka.ac.id',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ];

        $this->post(route('register.store'), $form)->assertRedirect(route('login'));
        $user = User::where('username', '2303045097')->firstOrFail();
        $ticket = AccountTicket::where('username', '2303045097')->firstOrFail();

        $this->actingAs($admin)->delete(route('admin.tiket.hapus', $ticket))->assertRedirect();

        $this->assertModelMissing($ticket);
        $this->assertModelMissing($user);
        $this->assertFalse(StudentSetting::where('student_ref', $user->student_ref)->exists());

        // NIM dan email yang sama bisa dipakai mendaftar ulang
        $this->post(route('logout'));
        $this->post(route('register.store'), $form)->assertRedirect(route('login'))->assertSessionHasNoErrors();

        // Setelah disetujui, menghapus riwayat tiket tidak menyentuh akun yang sudah aktif
        $ticket = AccountTicket::where('username', '2303045097')->firstOrFail();
        $this->actingAs($admin)->post(route('admin.tiket.setujui', $ticket))->assertRedirect();
        $this->actingAs($admin)->delete(route('admin.tiket.hapus', $ticket))->assertRedirect();

        $this->assertModelMissing($ticket);
        $this->assertTrue((bool) User::where('username', '2303045097')->firstOrFail()->is_active);
    }

    public function test_halaman_publik_menyebut_persetujuan_admin_dan_prodi_yang_sama_dengan_formulir(): void
    {
        $this->get(route('login'))->assertOk()->assertDontSee('tanpa menunggu');
        $this->get(route('register'))->assertOk()
            ->assertDontSee('Tidak perlu menunggu persetujuan')
            ->assertSee('Teknologi Rekayasa Mekatronika');
        $this->get('/')->assertOk()
            ->assertDontSee('Teknik Industri')
            ->assertSee('Teknologi Rekayasa Mekatronika');
    }

    public function test_daftar_mandiri_menolak_nim_dan_email_duplikat(): void
    {
        Mail::fake();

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

    public function test_dosen_bisa_daftar_lewat_halaman_khusus_dengan_kode_akses(): void
    {
        Mail::fake();
        config(['risk.staff_invite_code' => 'FTII-DPA-2026']);

        $admin = User::create([
            'name' => 'Admin FTII',
            'username' => 'admin_staff_test',
            'email' => 'admin.staff@uhamka.ac.id',
            'password' => 'admin1234',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->post(route('register.staff.store'), [
            'name' => 'Dr. Andi Wijaya',
            'username' => '0315088801',
            'role' => User::ROLE_DPA,
            'email' => 'andi.wijaya@uhamka.ac.id',
            'password' => 'dosen1234',
            'password_confirmation' => 'dosen1234',
            'invite_code' => 'FTII-DPA-2026',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $dpa = User::where('username', '0315088801')->firstOrFail();
        $this->assertSame(User::ROLE_DPA, $dpa->role);
        $this->assertFalse((bool) $dpa->is_active);

        $ticket = AccountTicket::where('username', '0315088801')->firstOrFail();
        $this->actingAs($admin)->post(route('admin.tiket.setujui', $ticket))->assertRedirect();
        $this->assertTrue((bool) $dpa->fresh()->is_active);

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'username' => '0315088801',
            'password' => 'dosen1234',
        ])->assertRedirect(route('beranda'));
        $this->assertAuthenticatedAs($dpa);
    }

    public function test_daftar_staf_menolak_kode_akses_salah_dan_peran_admin(): void
    {
        Mail::fake();
        config(['risk.staff_invite_code' => 'FTII-DPA-2026']);

        $this->post(route('register.staff.store'), [
            'name' => 'Salah Kode',
            'username' => '0315088802',
            'role' => User::ROLE_DPA,
            'email' => 'salah.kode@uhamka.ac.id',
            'password' => 'dosen1234',
            'password_confirmation' => 'dosen1234',
            'invite_code' => 'SALAH-123',
        ])->assertSessionHasErrors('invite_code');
        $this->assertDatabaseMissing('users', ['username' => '0315088802']);

        $this->post(route('register.staff.store'), [
            'name' => 'Coba Admin',
            'username' => '0315088803',
            'role' => User::ROLE_ADMIN,
            'email' => 'coba.admin2@uhamka.ac.id',
            'password' => 'dosen1234',
            'password_confirmation' => 'dosen1234',
            'invite_code' => 'FTII-DPA-2026',
        ])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['username' => '0315088803']);
    }
}
