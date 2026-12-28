<?php

namespace Tests\Feature;

use App\Models\AcademicRecord;
use App\Models\ModelVersion;
use App\Models\RiskResult;
use App\Models\User;
use App\Services\LlmAdvisor;
use App\Services\Pseudonym;
use App\Services\RiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Temuan T-2 sampai T-5 dari laporan pengujian tim, 27 Desember 2026. */
class TeamFindingsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $username, string $name): User
    {
        return User::create([
            'name' => $name, 'username' => $username, 'role' => $role, 'password' => 'rahasia123', 'is_active' => true,
            'student_ref' => $role === User::ROLE_STUDENT ? Pseudonym::ref($username) : null,
        ]);
    }

    public function test_t2_kode_samaran_di_saran_ai_dikembalikan_menjadi_nama_mata_kuliah(): void
    {
        config(['services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        $answer = [
            'score' => 5.2,
            'encouragement' => 'Masih ada waktu untuk memperbaiki MK-1 sebelum UAS.',
            'factors' => [['key' => 'min_attendance', 'label' => 'Kehadiran terendah', 'detail' => 'Kehadiran pada mata kuliah [MK-2] hanya 60%.', 'points' => 1.2, 'share' => 100]],
            'suggestions' => [
                'Kejar nilai UAS pada MK anonim ketiga sebelum tenggat.',
                'Temui dosen mata kuliah MK-2 minggu ini.',
                'Periksa jadwal MK-9 bersama DPA.',
                'Rapikan catatan untuk 3 MK semester ini.',
            ],
        ];
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]]])]);

        $result = (new LlmAdvisor)->assessRisk(
            ['ips' => 2.4, 'attendance' => 70, 'min_attendance' => 60, 'low_attendance_courses' => 1],
            [['course_name' => 'Big Data', 'credits' => 3], ['course_name' => 'Etika Profesi', 'credits' => 2], ['course_name' => 'Keamanan Informasi', 'credits' => 3]],
        );

        $this->assertSame('Masih ada waktu untuk memperbaiki Big Data sebelum UAS.', $result['encouragement']);
        $this->assertSame('Kehadiran pada Etika Profesi hanya 60%.', $result['factors'][0]['detail']);
        $this->assertSame([
            'Kejar nilai UAS pada Keamanan Informasi sebelum tenggat.',
            'Temui dosen Etika Profesi minggu ini.',
            'Periksa jadwal salah satu mata kuliah bersama DPA.',
            'Rapikan catatan untuk 3 MK semester ini.',
        ], $result['suggestions']);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'MK-3')
            && ! str_contains($request->body(), 'Big Data')
            && ! str_contains($request->body(), 'Etika Profesi')
            && ! str_contains($request->body(), 'Keamanan Informasi'));
    }

    public function test_t3_beda_tingkat_antara_ai_dan_rumus_masuk_prioritas_selisih(): void
    {
        $student = $this->user(User::ROLE_STUDENT, '2399045201', 'Mahasiswa Selisih');
        $same = $this->user(User::ROLE_STUDENT, '2399045202', 'Mahasiswa Sepakat');
        $validator = $this->user(User::ROLE_VALIDATOR, 'validator-uji', 'Validator Uji');
        $features = ['ips' => 3.8, 'ipk' => 3.8, 'attendance' => 98, 'min_attendance' => 95];
        foreach ([[$student, 7.4, 'tinggi'], [$same, 0.0, 'rendah']] as [$owner, $score, $level]) {
            RiskResult::create([
                'student_ref' => $owner->student_ref, 'semester' => 5, 'score' => $score, 'level' => $level,
                'features' => $features, 'factors' => [], 'suggestions' => [], 'llm_generated' => true, 'data_as_of' => now(),
            ]);
        }

        $this->actingAs($validator)->get(route('validator.audit', ['status' => 'selisih']))
            ->assertOk()->assertSee('Mahasiswa Selisih')->assertDontSee('Mahasiswa Sepakat');
    }

    public function test_koreksi_validator_mengganti_kalimat_penyemangat_dan_diberi_keterangan(): void
    {
        $student = $this->user(User::ROLE_STUDENT, '2399045203', 'Mahasiswa Koreksi');
        AcademicRecord::create([
            'student_ref' => $student->student_ref, 'semester' => 2, 'course_code' => 'IF201', 'course_name' => 'Struktur Data',
            'credits' => 3, 'attendance' => 95, 'uts_score' => 85, 'assignment_score' => 88, 'is_official_khs' => false,
        ]);
        $result = app(RiskService::class)->refresh($student->student_ref);
        $this->assertSame('rendah', $result->level);
        $this->actingAs($student)->get(route('mhs.ringkasan'))->assertOk()->assertSee('Kerja bagus!')->assertDontSee('dikoreksi Validator');

        $this->actingAs($this->user(User::ROLE_VALIDATOR, 'validator-koreksi', 'Validator Koreksi'))
            ->post(route('validator.audit.store', $result), ['verdict' => 'perlu_koreksi', 'expected_level' => 'tinggi', 'apply_override' => 1])
            ->assertRedirect();

        $this->actingAs($student)->get(route('mhs.ringkasan'))->assertOk()
            ->assertSee('Risiko tinggi')->assertSee('Tingkat risiko ini sudah dikoreksi Validator.')->assertDontSee('Kerja bagus!');
    }

    public function test_t4_model_di_bawah_target_tidak_bisa_diaktifkan(): void
    {
        $active = ModelVersion::create(['version' => 'aturan-v1', 'algorithm' => 'Aturan', 'params' => ['sedang' => 2.5, 'tinggi' => 5.0, 'engine' => 'rule'], 'macro_f1' => 0.8, 'recall_high' => 0.9, 'meets_target' => true, 'is_active' => true]);
        $weak = ModelVersion::create(['version' => 'aturan-v2', 'algorithm' => 'Aturan', 'params' => ['sedang' => 2.5, 'tinggi' => 5.0, 'engine' => 'rule'], 'macro_f1' => 0.41, 'recall_high' => 0.3, 'meets_target' => false, 'is_active' => false]);

        $this->actingAs($this->user(User::ROLE_ADMIN, 'admin-uji', 'Admin Uji'))
            ->post(route('admin.model.aktifkan', $weak))
            ->assertSessionHasErrors(['activate' => 'Metrik versi ini di bawah target. Model yang aktif tetap dipakai.']);

        $this->assertTrue($active->fresh()->is_active);
        $this->assertFalse($weak->fresh()->is_active);
    }

    public function test_t5_panduan_singkat_tampil_per_peran_dan_bisa_dibuka_lagi(): void
    {
        $pages = [
            User::ROLE_STUDENT => ['mhs.ringkasan', 'Unggah KHS berbentuk CSV, XLSX, atau PDF.'],
            User::ROLE_DPA => ['dpa.bimbingan', 'Klik Prioritas Dihubungi untuk melihat siapa yang perlu dibantu dulu.'],
            User::ROLE_VALIDATOR => ['validator.audit', 'Pilih Sesuai atau Perlu Koreksi'],
            User::ROLE_ADMIN => ['admin.dasbor', 'Setujui pendaftaran dan permintaan reset kata sandi.'],
        ];

        foreach ($pages as $role => [$route, $text]) {
            $user = $this->user($role, 'panduan-'.$role, 'Pengguna '.$role);
            $this->actingAs($user)->get(route($route))->assertOk()->assertSee($text)->assertDontSee('Buka panduan singkat');
            $this->post(route('onboarding.dismiss'))->assertRedirect();
            $this->actingAs($user->fresh())->get(route($route))->assertOk()->assertDontSee($text)->assertSee('Buka panduan singkat');
            $this->post(route('onboarding.reopen'))->assertRedirect();
            $this->actingAs($user->fresh())->get(route($route))->assertSee($text);
        }
    }
}
