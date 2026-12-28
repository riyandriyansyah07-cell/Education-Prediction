<?php

namespace Tests\Feature;

use App\Models\AcademicRecord;
use App\Models\AccessLog;
use App\Models\ChatMessage;
use App\Models\DpaNotification;
use App\Models\GuidanceNote;
use App\Models\RiskResult;
use App\Models\SkpiDocument;
use App\Models\StudentSetting;
use App\Models\User;
use App\Services\Pseudonym;
use App\Services\RiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Akses data: DPA mengikuti penetapan bimbingan, AI eksternal bersifat opt-in, dan setiap akses tercatat. */
class DataAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $dpa;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['risk.engine' => 'gemini', 'services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '{"score":7.4,"factors":[],"suggestions":["Temui DPA minggu ini."]}']]]]],
        ])]);

        $this->dpa = $this->account(User::ROLE_DPA, 'dpa-uji', 'Dosen Uji Akses');
        $this->student = $this->account(User::ROLE_STUDENT, '2399045101', 'Mahasiswa Uji Akses', $this->dpa);
        AcademicRecord::create([
            'student_ref' => $this->student->student_ref, 'semester' => 5, 'course_code' => 'IF501', 'course_name' => 'Big Data',
            'credits' => 3, 'attendance' => 60, 'uts_score' => 30, 'assignment_score' => 35, 'is_official_khs' => false,
        ]);
    }

    private function account(string $role, string $username, string $name, ?User $dpa = null): User
    {
        return User::create([
            'name' => $name, 'username' => $username, 'role' => $role, 'password' => 'rahasia123', 'is_active' => true,
            'student_ref' => $role === User::ROLE_STUDENT ? Pseudonym::ref($username) : null, 'dpa_id' => $dpa?->id,
        ]);
    }

    private function skpi(): SkpiDocument
    {
        return SkpiDocument::create([
            'student_ref' => $this->student->student_ref, 'type' => SkpiDocument::TYPE_IT, 'file_path' => 'skpi/uji.pdf',
            'original_name' => 'uji.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10,
            'verification_status' => SkpiDocument::STATUS_MENUNGGU,
        ]);
    }

    public function test_dpa_langsung_melihat_mahasiswa_yang_ditetapkan(): void
    {
        app(RiskService::class)->refresh($this->student->student_ref);
        $doc = $this->skpi();
        $this->assertSame(1, DpaNotification::where('dpa_id', $this->dpa->id)->count());

        $this->actingAs($this->dpa)->get(route('dpa.bimbingan'))->assertOk()->assertSee('Mahasiswa Uji Akses');
        $this->get(route('dpa.bimbingan.show', $this->student))->assertOk();
        $this->post(route('dpa.bimbingan.catatan', $this->student), [
            'guidance_date' => now()->toDateString(), 'topic' => 'Topik bimbingan', 'follow_up_action' => 'Tindak lanjut', 'follow_up_status' => StudentSetting::STATUS_SUDAH,
        ])->assertRedirect();
        $this->get(route('dpa.riwayat'))->assertOk()->assertSee('Topik bimbingan');
        $this->getJson(route('notifikasi.cek'))->assertOk()->assertJson(['pending_skpi' => 1]);
        $this->postJson(route('dpa.chatbot.kirim'), ['message' => 'Ringkas kondisi bimbingan saya'])->assertOk();
        $this->post(route('skpi.dokumen.verifikasi', $doc), ['decision' => SkpiDocument::STATUS_TERVERIFIKASI])->assertRedirect();

        $actions = AccessLog::where('student_ref', $this->student->student_ref)->where('actor_id', $this->dpa->id)->pluck('action')->all();
        foreach (['daftar_bimbingan', 'detail_faktor', 'catat_bimbingan', 'ringkasan_chatbot', 'verifikasi_skpi'] as $action) {
            $this->assertContains($action, $actions);
        }
        $this->actingAs($this->student)->get(route('mhs.catatan'))->assertOk()->assertSee('Membuka daftar bimbingan')->assertSee('Dosen Uji Akses');
        $this->get(route('mhs.privasi'))->assertOk()->assertDontSee('Berikan izin')->assertSee('otomatis bisa melihat hasilmu');
    }

    public function test_semua_jalur_tertutup_untuk_dpa_yang_tidak_ditetapkan(): void
    {
        $doc = $this->skpi();
        $lain = $this->account(User::ROLE_DPA, 'dpa-lain', 'Dosen Lain');

        $this->actingAs($lain)->get(route('dpa.bimbingan'))->assertOk()
            ->assertDontSee('Mahasiswa Uji Akses')->assertSee('Belum ada mahasiswa bimbingan');
        $this->get(route('dpa.bimbingan.show', $this->student))->assertForbidden();
        $this->post(route('dpa.bimbingan.catatan', $this->student), [
            'guidance_date' => now()->toDateString(), 'topic' => 'x', 'follow_up_action' => 'x', 'follow_up_status' => StudentSetting::STATUS_SUDAH,
        ])->assertForbidden();
        $this->post(route('dpa.bimbingan.monitoring', $this->student), ['follow_up_status' => StudentSetting::STATUS_SUDAH])->assertForbidden();
        $this->get(route('skpi.dokumen.show', $doc))->assertForbidden();
        $this->post(route('skpi.dokumen.verifikasi', $doc), ['decision' => SkpiDocument::STATUS_TERVERIFIKASI])->assertForbidden();
        $this->getJson(route('notifikasi.cek'))->assertOk()->assertJson(['pending_skpi' => 0, 'items' => []]);
        $reply = $this->postJson(route('dpa.chatbot.kirim'), ['message' => 'Bagaimana kondisi Mahasiswa Uji Akses?'])->assertOk()->json('reply.content');
        $this->assertStringNotContainsString('Mahasiswa Uji Akses', $reply);

        $this->assertSame(0, GuidanceNote::count());
        $this->assertSame(0, AccessLog::where('actor_id', $lain->id)->count());
    }

    public function test_akses_berpindah_saat_dpa_diganti(): void
    {
        $baru = $this->account(User::ROLE_DPA, 'dpa-baru', 'Dosen Baru');
        app(RiskService::class)->refresh($this->student->student_ref);
        $this->actingAs($this->dpa)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Ringkas kondisi bimbingan saya'])->assertOk();
        $this->assertSame(1, DpaNotification::where('dpa_id', $this->dpa->id)->count());
        $this->assertSame(2, ChatMessage::where('dpa_id', $this->dpa->id)->count());

        $this->actingAs($this->account(User::ROLE_ADMIN, 'admin-uji', 'Admin Uji'))
            ->put(route('admin.akun.update', $this->student), ['name' => $this->student->name, 'dpa_id' => $baru->id])
            ->assertRedirect(route('admin.akun'));

        $this->actingAs($this->dpa)->get(route('dpa.bimbingan.show', $this->student))->assertForbidden();
        $this->assertSame(0, DpaNotification::where('dpa_id', $this->dpa->id)->count());
        $this->assertSame(0, ChatMessage::where('dpa_id', $this->dpa->id)->count());
        $this->actingAs($baru)->get(route('dpa.bimbingan.show', $this->student))->assertOk();
    }

    public function test_data_tidak_dikirim_ke_ai_eksternal_tanpa_izin(): void
    {
        $result = app(RiskService::class)->refresh($this->student->student_ref);
        $this->assertFalse((bool) $result->llm_generated);
        $this->actingAs($this->student)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Kenapa risikoku tinggi?'])
            ->assertOk()->assertJsonPath('reply.source', ChatMessage::SOURCE_RULE);
        Http::assertNothingSent();

        $this->post(route('mhs.privasi.ai'), ['allowed' => 1])->assertRedirect(route('mhs.privasi'));
        $result = RiskResult::where('student_ref', $this->student->student_ref)->firstOrFail();
        $this->assertTrue((bool) $result->llm_generated);
        $this->assertSame(7.4, (float) $result->score);
        Http::assertSent(fn ($r) => ! str_contains($r->body(), 'Mahasiswa Uji Akses') && ! str_contains($r->body(), '2399045101') && ! str_contains($r->body(), 'Big Data'));

        $sent = count(Http::recorded());
        $this->post(route('mhs.privasi.ai'), ['allowed' => 0]);
        $this->assertFalse((bool) $result->fresh()->llm_generated);
        $this->assertCount($sent, Http::recorded());
        $this->assertSame(
            ['izin_ai_diberikan', 'izin_ai_dicabut'],
            AccessLog::where('action', 'like', 'izin_ai_%')->orderBy('id')->pluck('action')->all()
        );
    }

    public function test_asisten_dpa_memakai_aturan_bila_ada_bimbingan_yang_menolak_ai(): void
    {
        $this->allowExternalAi($this->student);
        $menolak = $this->account(User::ROLE_STUDENT, '2399045102', 'Mahasiswa Menolak', $this->dpa);

        $this->actingAs($this->dpa)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Ringkas kondisi bimbingan saya'])
            ->assertOk()->assertJsonPath('reply.source', ChatMessage::SOURCE_RULE);
        Http::assertNothingSent();

        $this->allowExternalAi($menolak);
        $this->postJson(route('dpa.chatbot.kirim'), ['message' => 'Ringkas kondisi bimbingan saya'])
            ->assertOk()->assertJsonPath('reply.source', ChatMessage::SOURCE_AI);
    }

    public function test_dasbor_ekspor_dan_audit_tercatat_per_mahasiswa(): void
    {
        app(RiskService::class)->refresh($this->student->student_ref);
        $admin = $this->account(User::ROLE_ADMIN, 'admin-uji', 'Admin Uji Akses');
        $validator = $this->account(User::ROLE_VALIDATOR, 'validator-uji', 'Validator Uji Akses');
        $this->skpi();

        $this->actingAs($admin)->get(route('admin.dasbor'))->assertOk()->assertSee('Akses DPA aktif');
        $this->get(route('admin.dasbor'))->assertOk();
        $this->get(route('admin.dasbor.ekspor', ['format' => 'csv']))->assertOk();
        $this->get(route('admin.skpi'))->assertOk();
        $this->actingAs($validator)->get(route('validator.audit'))->assertOk();
        $this->get(route('validator.audit.ekspor', ['format' => 'csv']))->assertOk();

        $this->assertEqualsCanonicalizing(
            ['dasbor_admin', 'ekspor_admin', 'daftar_skpi', 'daftar_validasi', 'ekspor_validasi'],
            AccessLog::where('student_ref', $this->student->student_ref)->pluck('action')->all(),
            'Setiap aksi dicatat sekali walau halaman dibuka berulang dalam 5 menit.'
        );
        $this->actingAs($this->student)->get(route('mhs.catatan'))->assertOk()
            ->assertSee('Mengekspor rekap risiko mahasiswa')->assertSee('Admin Uji Akses');
    }
}
