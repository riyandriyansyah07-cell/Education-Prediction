<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\User;
use App\Support\ChatMasker;
use Closure;
use Illuminate\Support\Collection;

/**
 * Alur jawaban bersama untuk chatbot mahasiswa (AcademicChatbot) dan DPA (DpaChatbot):
 * 1. Pesan bernada menyakiti diri dijawab dengan pesan dukungan tetap, tanpa dikirim ke LLM.
 * 2. LLM (Gemini/DeepSeek) dengan data yang sudah disamarkan ChatMasker, hanya bila mahasiswanya
 *    mengizinkan AI eksternal di menu Privasi.
 * 3. Jawaban aturan bila izin belum ada, LLM tidak aktif, atau gagal, sehingga chatbot tetap menjawab.
 */
abstract class Chatbot
{
    /** Jumlah pesan terakhir yang ikut dikirim sebagai konteks percakapan. */
    public const HISTORY_LIMIT = 10;

    private const CRISIS_PATTERN = '/bunuh\s*diri|(?:meng)?akhiri\s+hidup|(?:ingin|pengen|pengin|pingin|mau|mending|lebih\s+baik)\s+mati\b|(?:gak|ga|nggak|enggak|tidak|tak)\s+(?:mau|ingin|pengen|kuat|sanggup)\s+(?:lagi\s+)?hidup|(?:capek|cape|lelah)\s+hidup|(?:menyakiti|nyakitin|melukai|lukai)\s+(?:diri|badan)|self[\s\-]?harm|suicid/iu';

    public function __construct(protected LlmAdvisor $llm) {}

    /**
     * @param  Collection<int,ChatMessage>  $history  pesan sebelumnya, urut dari yang terlama
     * @param  int|null  $studentId  mahasiswa yang halamannya sedang dibuka (hanya dipakai DPA)
     * @return array{content:string,source:string,student_refs:list<string>,summary_refs:list<string>}
     */
    final public function reply(User $user, string $message, Collection $history, ?int $studentId = null): array
    {
        if (preg_match(self::CRISIS_PATTERN, $message)) {
            return ['content' => $this->supportMessage(), 'source' => ChatMessage::SOURCE_SUPPORT, 'student_refs' => [], 'summary_refs' => []];
        }

        ['masker' => $masker, 'prompt' => $prompt, 'fallback' => $fallback, 'student_refs' => $refs,
            'summary_refs' => $summaryRefs, 'external_ai' => $externalAi]
            = $this->prepare($user, $message, $history, $studentId);
        $read = ['student_refs' => $refs, 'summary_refs' => $summaryRefs];

        $answer = $externalAi ? $this->llm->chat($prompt, $this->conversation($history, $message, $masker)) : null;
        if ($answer !== null) {
            return ['content' => $masker->unmask($answer), 'source' => ChatMessage::SOURCE_AI] + $read;
        }

        $afterCrisis = $history->last()?->source === ChatMessage::SOURCE_SUPPORT;

        return $afterCrisis
            ? ['content' => $this->supportMessage(), 'source' => ChatMessage::SOURCE_SUPPORT, 'student_refs' => [], 'summary_refs' => []]
            : ['content' => $fallback(), 'source' => ChatMessage::SOURCE_RULE] + $read;
    }

    /**
     * Pertanyaan pembuka yang relevan dengan kondisi data pengguna.
     *
     * @return list<string>
     */
    abstract public function starters(User $user, ?int $studentId = null): array;

    /**
     * Kumpulkan data milik pengguna beserta penyamarnya.
     *
     * @param  Collection<int,ChatMessage>  $history
     * @return array{masker:ChatMasker,prompt:string,fallback:Closure():string,student_refs:list<string>,summary_refs:list<string>,external_ai:bool}
     */
    abstract protected function prepare(User $user, string $message, Collection $history, ?int $studentId): array;

    abstract protected function supportMessage(): string;

    /**
     * Susun riwayat menjadi giliran user/assistant yang berselang-seling dan sudah disamarkan.
     *
     * @return list<array{role:string,content:string}>
     */
    private function conversation(Collection $history, string $message, ChatMasker $masker): array
    {
        $turns = $history->take(-self::HISTORY_LIMIT)
            ->skipUntil(fn (ChatMessage $m) => $m->role === ChatMessage::ROLE_USER)
            ->map(fn (ChatMessage $m) => [
                'role' => $m->role,
                // Curahan hati tidak diteruskan apa adanya; LLM cukup tahu konteksnya agar tetap berempati
                'content' => $m->role === ChatMessage::ROLE_USER && preg_match(self::CRISIS_PATTERN, $m->content)
                    ? '(Pengguna menyampaikan soal pikiran untuk menyakiti diri.)'
                    : $masker->mask($m->content),
            ])
            ->values()
            ->all();
        $turns[] = ['role' => ChatMessage::ROLE_USER, 'content' => $masker->mask($message)];

        return $turns;
    }
}
