<?php

namespace Tests\Feature;

use App\Models\AcademicRecord;
use App\Models\AccessLog;
use App\Models\ChatMessage;
use App\Models\GuidanceNote;
use App\Models\StudentSetting;
use App\Models\User;
use App\Services\Pseudonym;
use App\Services\RiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DpaChatbotTest extends TestCase
{
    use RefreshDatabase;

    private User $dpa;

    private User $rafa;

    private User $yobi;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['risk.engine' => 'rule', 'services.llm.provider' => 'none', 'services.llm.api_key' => '']);

        $this->dpa = $this->dpaUser('0312058801', 'Dr. Hanafi Rahmat, M.Kom.');
        // Rafa: semester 5 aman, semester 6 berat dengan kehadiran rendah
        $this->rafa = $this->student($this->dpa, '2303045029', 'Muhammad Rafa Kuswanto');
        $this->course($this->rafa, 5, 'Statistika Dasar', ['grade_input' => 'A', 'is_official_khs' => true]);
        $this->course($this->rafa, 6, 'Sistem Basis Data', ['attendance' => 60, 'uts_score' => 30, 'assignment_score' => 35]);
        $this->yobi = $this->student($this->dpa, '2303045007', 'Muhammad Yobi Fazri');
        $this->course($this->yobi, 6, 'Rekayasa Perangkat Lunak', ['course_code' => 'IF602', 'attendance' => 96, 'uts_score' => 90, 'assignment_score' => 92]);
        foreach ([$this->rafa, $this->yobi] as $s) {
            app(RiskService::class)->refresh($s->student_ref);
        }
    }

    private function dpaUser(string $username, string $name): User
    {
        return User::create(['name' => $name, 'username' => $username, 'role' => User::ROLE_DPA, 'password' => 'rahasia123', 'is_active' => true]);
    }

    private function student(User $dpa, string $nim, string $name): User
    {
        return $this->allowExternalAi($this->grantDpaConsent(User::create([
            'name' => $name, 'username' => $nim, 'role' => User::ROLE_STUDENT, 'password' => 'rahasia123',
            'student_ref' => Pseudonym::ref($nim), 'dpa_id' => $dpa->id, 'is_active' => true,
        ])));
    }

    private function course(User $s, int $semester, string $name, array $values): void
    {
        AcademicRecord::create($values + [
            'student_ref' => $s->student_ref, 'semester' => $semester, 'course_code' => 'IF'.$semester.'01', 'course_name' => $name,
            'credits' => 3, 'attendance' => 95, 'is_official_khs' => false,
        ]);
    }

    private function useGemini(string $answer): void
    {
        config(['services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $answer]]]]],
        ])]);
    }

    private function ask(string $message, array $extra = [], string $source = 'aturan'): string
    {
        return $this->actingAs($this->dpa)->postJson(route('dpa.chatbot.kirim'), ['message' => $message] + $extra)
            ->assertOk()->assertJsonPath('reply.source', $source)->json('reply.content');
    }

    private function sentPayload(): string
    {
        return json_encode(Http::recorded()->last()[0]->data(), JSON_UNESCAPED_UNICODE);
    }

    public function test_ai_menerima_mahasiswa_tersamar_dan_jawabannya_memakai_nama_asli(): void
    {
        GuidanceNote::create(['student_ref' => $this->rafa->student_ref, 'dpa_id' => $this->dpa->id, 'guidance_date' => now(), 'topic' => 'Masalah keluarga', 'follow_up_action' => 'Rahasia orang tua', 'follow_up_status' => 'dijadwalkan']);
        ChatMessage::create(['student_ref' => $this->rafa->student_ref, 'role' => 'user', 'content' => 'curhat pribadi ke chatbot']);
        // Urut nama: MHS-1 Muhammad Rafa Kuswanto, MHS-2 Muhammad Yobi Fazri
        $this->useGemini('Dampingi MHS-1 dulu karena MK-1.');

        $answer = $this->ask('gimana kondisi rafa (2303045029) di basis data, dibanding Yobi Fazri?', [], 'ai');
        $this->assertSame('Dampingi Muhammad Rafa Kuswanto dulu karena Sistem Basis Data.', $answer);

        $payload = $this->sentPayload();
        foreach (['Rafa', 'rafa', 'Kuswanto', 'Yobi', 'Fazri', '2303045029', '2303045007', 'Hanafi', 'Basis Data', 'basis data', 'Perangkat Lunak', 'Masalah keluarga', 'Rahasia orang tua', 'curhat pribadi'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
        $this->assertStringContainsString('gimana kondisi MHS-1 (MHS-1) di MK-1, dibanding MHS-2?', $payload);
    }

    public function test_data_mahasiswa_dpa_lain_tidak_pernah_ikut(): void
    {
        $lain = $this->student($this->dpaUser('0300000002', 'Sinta Maharani'), '2303045012', 'Nadia Permatasari');
        $this->course($lain, 6, 'Kriptografi Terapan', ['attendance' => 50, 'uts_score' => 10]);
        app(RiskService::class)->refresh($lain->student_ref);

        foreach (['Siapa yang perlu saya hubungi dulu?', 'Siapa yang kehadirannya di bawah 75%?', 'Kenapa mahasiswa ini berisiko?', 'Bagaimana kondisi Nadia Permatasari?', '2303045012'] as $q) {
            $answer = $this->ask($q, ['student_id' => $lain->id]);
            $this->assertStringNotContainsString('Kriptografi', $answer);
            $this->assertStringNotContainsString('Nadia', $answer);
        }

        $this->useGemini('Baik.');
        $this->ask('Kenapa mahasiswa ini berisiko?', ['student_id' => $lain->id], 'ai');
        $this->assertStringContainsString('\"halaman_terbuka\":null', $this->sentPayload());
        $this->assertStringContainsString('\"total_bimbingan\":2', $this->sentPayload());
        $this->assertSame(0, AccessLog::where('student_ref', $lain->student_ref)->count());
    }

    public function test_jawaban_cadangan_untuk_pemantauan_bimbingan(): void
    {
        $prioritas = $this->ask('Siapa yang perlu saya hubungi dulu?');
        $this->assertStringContainsString('- Muhammad Rafa Kuswanto: Tinggi', $prioritas);
        $this->assertStringNotContainsString('Yobi', $prioritas);

        $this->assertStringContainsString('- Muhammad Rafa Kuswanto: rendah menjadi tinggi', $this->ask('Mahasiswa mana yang risikonya naik?'));
        $this->assertStringContainsString('Sistem Basis Data (60,0%)', $this->ask('Siapa yang kehadirannya di bawah 75%?'));
        $this->assertStringContainsString('Anda membimbing 2 mahasiswa aktif', $this->ask('Ringkas kondisi bimbingan saya'));
        $this->assertStringContainsString('Tinggi: mulai 5,0', $this->ask('Bagaimana risiko dihitung?'));

        StudentSetting::updateOrCreate(['student_ref' => $this->rafa->student_ref], ['follow_up_status' => StudentSetting::STATUS_DIJADWALKAN]);
        $this->assertStringContainsString('Tidak ada mahasiswa berisiko', $this->ask('Siapa yang perlu saya hubungi dulu?'));
    }

    public function test_mengenali_mahasiswa_dari_nama_panggilan_nim_halaman_dan_percakapan(): void
    {
        $rafa = 'Muhammad Rafa Kuswanto (2303045029), semester 6: risiko Tinggi';
        $this->assertStringStartsWith($rafa, $this->ask('rafa kenapa?'));
        $this->assertStringStartsWith($rafa, $this->ask('Kenapa bisa begitu?'));
        $this->assertStringStartsWith('Muhammad Yobi Fazri', $this->ask('cek 2303045007'));
        $this->assertStringStartsWith($rafa, $this->ask('Kenapa mahasiswa ini berisiko?', ['student_id' => $this->rafa->id]));
        $this->assertStringContainsString('lebih dari satu mahasiswa', $this->ask('Bagaimana dengan Muhammad?'));
    }

    public function test_mahasiswa_melihat_akses_chatbot_dpa_di_catatan_akses(): void
    {
        $this->ask('rafa kenapa?');
        $this->assertSame(
            [$this->rafa->student_ref],
            AccessLog::where('actor_id', $this->dpa->id)->where('action', 'tanya_chatbot')->orderBy('id')->pluck('student_ref')->all()
        );
        $this->actingAs($this->rafa)->get(route('mhs.catatan'))->assertOk()->assertSee('Bertanya ke asisten akademik (chatbot)');
        $this->actingAs($this->yobi)->get(route('mhs.catatan'))->assertOk()
            ->assertDontSee('Bertanya ke asisten akademik (chatbot)')
            ->assertSee('Asisten bimbingan membaca ringkasan risiko');
    }

    public function test_pertanyaan_pembuka_menyesuaikan_halaman(): void
    {
        $this->actingAs($this->dpa)->get(route('dpa.bimbingan.show', $this->rafa))->assertOk()->assertSee('data-student="'.$this->rafa->id.'"', false);
        $this->actingAs($this->dpa)->getJson(route('dpa.chatbot', ['mahasiswa' => $this->rafa->id]))
            ->assertOk()->assertJsonPath('starters.0', 'Kenapa risiko mahasiswa ini tinggi?');

        $baru = $this->dpaUser('0300000009', 'Dosen Baru');
        $this->actingAs($baru)->getJson(route('dpa.chatbot'))->assertOk()->assertJsonCount(1, 'starters');
        $this->actingAs($baru)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Siapa yang perlu dihubungi?'])
            ->assertOk()->assertSee('Belum ada mahasiswa bimbingan aktif');
    }

    public function test_pesan_menyakiti_diri_dijawab_panduan_pendampingan(): void
    {
        $this->useGemini('Baik.');
        $answer = $this->ask('Rafa bilang ingin mati, saya harus apa?', [], 'bantuan');

        $this->assertStringContainsString('119 ekstensi 8', $answer);
        $this->assertStringContainsString('Kalau ini tentang mahasiswa', $answer);
        Http::assertNothingSent();
    }

    public function test_riwayat_dpa_terpisah_dan_dibersihkan_saat_akun_mahasiswa_dihapus(): void
    {
        $lain = $this->dpaUser('0300000002', 'Sinta Maharani');
        $this->ask('rafa kenapa?');
        $this->actingAs($lain)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Halo'])->assertOk();
        $this->actingAs($this->rafa)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertOk();

        $this->actingAs($lain)->getJson(route('dpa.chatbot'))->assertJsonCount(2, 'messages')->assertDontSee('Rafa');
        $this->actingAs($this->rafa)->getJson(route('mhs.chatbot'))->assertJsonCount(2, 'messages')->assertDontSee('rafa kenapa?');

        $admin = User::create(['name' => 'Admin', 'username' => 'admin', 'role' => User::ROLE_ADMIN, 'password' => 'rahasia123', 'is_active' => true]);
        $this->actingAs($admin)->delete(route('admin.akun.hapus', $this->rafa))->assertRedirect();
        $this->assertSame([$lain->id], ChatMessage::distinct()->pluck('dpa_id')->all());

        $this->actingAs($lain)->delete(route('dpa.chatbot.hapus'))->assertRedirect();
        $this->assertSame(0, ChatMessage::count());
    }
}
