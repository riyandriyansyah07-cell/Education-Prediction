<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\AcademicChatbot;
use App\Services\AccessLogger;
use App\Services\Chatbot;
use App\Services\DpaChatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Chatbot untuk mahasiswa dan DPA. Riwayat hanya bisa dibuka dan dihapus pemiliknya. */
class ChatController extends Controller
{
    private const DISPLAY_LIMIT = 50;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'messages' => $this->recent($user, self::DISPLAY_LIMIT)->map($this->present(...)),
            'starters' => $this->bot($user)->starters($user, $request->integer('mahasiswa') ?: null),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            [
                'message' => ['required', 'string', 'max:1000'],
                // Halaman mahasiswa yang sedang dibuka DPA; diabaikan bila bukan bimbingannya
                'student_id' => ['nullable', 'integer'],
            ],
            [
                'message.required' => 'Tulis pertanyaan dulu.',
                'message.max' => 'Pertanyaan maksimal 1.000 karakter.',
            ]
        );

        $user = $request->user();
        $message = trim($data['message']);
        ['student_refs' => $refs, 'summary_refs' => $summaryRefs, 'content' => $content, 'source' => $source] = $this->bot($user)->reply(
            $user,
            $message,
            $this->recent($user, Chatbot::HISTORY_LIMIT),
            $data['student_id'] ?? null
        );

        $owner = $this->owner($user);
        $saved = DB::transaction(function () use ($owner, $message, $content, $source) {
            ChatMessage::create($owner + ['role' => ChatMessage::ROLE_USER, 'content' => $message]);

            return ChatMessage::create($owner + ['role' => ChatMessage::ROLE_ASSISTANT, 'content' => $content, 'source' => $source]);
        });

        // Tiap mahasiswa yang ringkasan atau rinciannya dibaca DPA melihatnya di Catatan akses miliknya
        AccessLogger::recordMany($user, $summaryRefs, 'ringkasan_chatbot');
        AccessLogger::recordMany($user, $user->isDpa() ? $refs : [$user->student_ref], 'tanya_chatbot');

        return response()->json(['reply' => $this->present($saved)]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        ChatMessage::where($this->owner($request->user()))->delete();

        return back()->with('status', 'Riwayat percakapan dengan asisten dihapus.');
    }

    private function bot(User $user): Chatbot
    {
        return app($user->isDpa() ? DpaChatbot::class : AcademicChatbot::class);
    }

    /** @return array<string,int|string> kolom pemilik percakapan */
    private function owner(User $user): array
    {
        return $user->isDpa() ? ['dpa_id' => $user->id] : ['student_ref' => (string) $user->student_ref];
    }

    /** @return Collection<int,ChatMessage> pesan terakhir, urut dari yang terlama */
    private function recent(User $user, int $limit): Collection
    {
        return ChatMessage::where($this->owner($user))->latest('id')->limit($limit)->get()->reverse()->values();
    }

    /** @return array{role:string,content:string,source:string|null} */
    private function present(ChatMessage $message): array
    {
        return $message->only(['role', 'content', 'source']);
    }
}
