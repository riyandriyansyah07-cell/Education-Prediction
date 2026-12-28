<?php

namespace Tests\Feature;

use App\Mail\AccountTicketMail;
use App\Models\AcademicRecord;
use App\Models\AccountTicket;
use App\Models\ModelVersion;
use App\Models\User;
use App\Services\Pseudonym;
use App\Support\Grades;
use App\Support\SheetValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BugfixVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function seedBase(): array
    {
        ModelVersion::create([
            'version' => 'aturan-v1',
            'algorithm' => 'Aturan berbobot',
            'params' => ['sedang' => 2.5, 'tinggi' => 5.0, 'engine' => 'rule'],
            'meets_target' => true,
            'is_active' => true,
        ]);

        $student = User::create([
            'name' => 'Mahasiswa Uji',
            'username' => '2303045901',
            'email' => 'mhs901@uhamka.test',
            'role' => User::ROLE_STUDENT,
            'password' => 'password123',
            'student_ref' => Pseudonym::ref('2303045901'),
            'is_active' => true,
        ]);

        $admin = User::create([
            'name' => 'Admin Uji',
            'username' => 'admin',
            'email' => 'admin@uhamka.ac.id',
            'role' => User::ROLE_ADMIN,
            'password' => 'password123',
            'is_active' => true,
        ]);

        return [$student, $admin];
    }

    public function test_bug01_normalisasi_kehadiran_desimal_rasio_persen_dan_khs_kosong(): void
    {
        $this->assertSame(85.0, Grades::normalizeAttendance('0.85'));
        $this->assertSame(100.0, Grades::normalizeAttendance('1.00'));
        $this->assertSame(100.0, Grades::normalizeAttendance('1'));
        $this->assertSame(1.0, Grades::normalizeAttendance('1%'));
        $this->assertSame(87.5, Grades::normalizeAttendance('14/16'));
        $this->assertSame(93.5, Grades::normalizeAttendance('93,5%'));
        $this->assertNull(Grades::normalizeAttendance('150'));

        $checked = SheetValidator::validate([
            ['semester', 'kode_mk', 'nama_mk', 'sks', 'nilai', 'kehadiran_persen'],
            ['5', 'IF501', 'Big Data', '3', 'A', '0.92'],
            ['5', 'IF502', 'Keamanan Informasi', '3', 'B', '14/16'],
            ['5', 'EP501', 'Etika Profesional', '2', 'A', ''],
        ], '2303045901');

        $this->assertSame([], $checked['errors']);
        $this->assertSame(92.0, $checked['records'][0]['attendance']);
        $this->assertSame(87.5, $checked['records'][1]['attendance']);
        $this->assertSame(100.0, $checked['records'][2]['attendance']);
    }

    public function test_bug01_impor_berkas_dengan_spasi_tak_pecah_dan_kata_persen(): void
    {
        [$student] = $this->seedBase();
        $header = "semester,kode_mk,nama_mk,sks,nilai,kehadiran_persen\n";

        $this->actingAs($student)->post(route('mhs.impor.store'), ['file' => UploadedFile::fake()->createWithContent(
            'spasi.csv',
            $header."5,IF501,Big Data,3,A,92 persen\n5,IF502,Keamanan Informasi,3,B,\"93,5\u{00A0}%\"\n5,IF503,Pemrograman Lanjut,3,A\u{00A0},88\u{202F}%\n"
        )])->assertSessionHasNoErrors()->assertSessionMissing('import_errors');
        $this->assertSame([92.0, 93.5, 88.0], AcademicRecord::orderBy('course_code')->pluck('attendance')->map(fn ($v) => (float) $v)->all());

        // Nilai yang tetap tidak dikenal ditampilkan apa adanya supaya mudah dicari di berkas
        $this->post(route('mhs.impor.store'), ['file' => UploadedFile::fake()->createWithContent('salah.csv', $header."6,IF601,Data Mining,3,A,hadir semua\n")]);
        $this->assertStringContainsString('Kehadiran "hadir semua" tidak dikenal', session('import_errors')[0]['message']);
    }

    public function test_bug02_reset_email_mengganti_email_dummy_dan_bisa_kirim_ulang(): void
    {
        Mail::fake();
        [$student, $admin] = $this->seedBase();

        $ticket = AccountTicket::create([
            'ticket_code' => 'TKT-20261206-RESET00001',
            'request_type' => AccountTicket::TYPE_RESET,
            'name' => $student->name,
            'username' => $student->username,
            'email' => 'mahasiswa.aktif@gmail.com',
            'status' => AccountTicket::STATUS_PENDING,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.tiket.setujui', $ticket))
            ->assertRedirect(route('admin.tiket'));

        // Email dummy .test harus diperbarui ke email aktif pada tiket
        $this->assertSame('mahasiswa.aktif@gmail.com', $student->fresh()->email);
        Mail::assertSent(AccountTicketMail::class, fn ($m) => $m->hasTo('mahasiswa.aktif@gmail.com') && $m->setPasswordUrl !== null);

        // Kirim ulang email reset
        $this->actingAs($admin)
            ->post(route('admin.tiket.kirim-ulang', $ticket->fresh()))
            ->assertRedirect(route('admin.tiket'));

        Mail::assertSent(AccountTicketMail::class, 2);
    }

    public function test_bug03_anti_duplikasi_mk_pada_impor_dan_input_manual(): void
    {
        [$student] = $this->seedBase();

        // Impor CSV dengan variasi spasi kode MK (IF 501 vs IF501) harus ditolak
        $csv = UploadedFile::fake()->createWithContent(
            'dup.csv',
            "semester,kode_mk,nama_mk,sks,nilai,kehadiran_persen\n5,IF501,Big Data,3,A,90\n5,IF 501,Big Data Lanjut,3,B,85\n"
        );

        $this->actingAs($student)
            ->post(route('mhs.impor.store'), ['file' => $csv])
            ->assertRedirect(route('mhs.impor'))
            ->assertSessionHas('import_errors');

        // Input manual: 2 kode sama dalam 1 submit ditolak
        $this->actingAs($student)->post(route('mhs.tambah-mk'), [
            'semester' => 5,
            'courses' => [
                ['course_code' => 'IF501', 'course_name' => 'Big Data', 'credits' => 3, 'attendance' => 90],
                ['course_code' => 'IF 501', 'course_name' => 'Big Data', 'credits' => 3, 'attendance' => 88],
            ],
        ])->assertSessionHasErrors('courses.1.course_code');

        // Simpan 1 MK valid
        $this->actingAs($student)->post(route('mhs.tambah-mk'), [
            'semester' => 5,
            'courses' => [
                ['course_code' => 'IF501', 'course_name' => 'Big Data', 'credits' => 3, 'attendance' => 90],
            ],
        ])->assertRedirect();

        // Input manual: nama MK identik dengan kode berbeda di semester sama harus ditolak
        $this->actingAs($student)->post(route('mhs.tambah-mk'), [
            'semester' => 5,
            'courses' => [
                ['course_code' => 'MK999', 'course_name' => 'big   data', 'credits' => 3, 'attendance' => 85],
            ],
        ])->assertSessionHasErrors('courses.0.course_name');

        // Input manual: variasi spasi IF 501 memperbarui record IF501 tanpa membuat baris duplikat
        $this->actingAs($student)->post(route('mhs.tambah-mk'), [
            'semester' => 5,
            'courses' => [
                ['course_code' => 'IF 501', 'course_name' => 'Big Data', 'credits' => 3, 'attendance' => 95],
            ],
        ])->assertRedirect();

        $this->assertSame(1, AcademicRecord::where('student_ref', $student->student_ref)->where('semester', 5)->count());
        $this->assertSame(95.0, (float) AcademicRecord::where('student_ref', $student->student_ref)->first()->attendance);
    }
}
