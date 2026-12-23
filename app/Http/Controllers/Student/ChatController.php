<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Services\AcademicChatbot;
use App\Services\AccessLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ChatController extends Controller
{
    private const DISPLAY_LIMIT = 50;

    public function index(Request $request, AcademicChatbot $bot): JsonResponse
    {
        return response()->json([
            'messages' => $this->recent($request->user()->student_ref, self::DISPLAY_LIMIT)->map($this->present(...)),
            'starters' => $bot->starters($request->user()),
        ]);
    }

    public function store(Request $request, AcademicChatbot $bot): JsonResponse
    {
        $data = $request->validate(
            ['message' => ['required', 'string', 'max:1000']],
            [
                'message.required' => 'Tulis pertanyaanmu dulu.',
                'message.max' => 'Pertanyaan maksimal 1.000 karakter.',
            ]
        );

        $user = $request->user();
        $ref = $user->student_ref;
        $message = trim($data['message']);
        $answer = $bot->reply($user, $message, $this->recent($ref, AcademicChatbot::HISTORY_LIMIT));

        $saved = DB::transaction(function () use ($ref, $message, $answer) {
            ChatMessage::create(['student_ref' => $ref, 'role' => ChatMessage::ROLE_USER, 'content' => $message]);

            return ChatMessage::create(['student_ref' => $ref, 'role' => ChatMessage::ROLE_ASSISTANT] + $answer);
        });
        AccessLogger::record($user, $ref, 'tanya_chatbot');

        return response()->json(['reply' => $this->present($saved)]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        ChatMessage::where('student_ref', $request->user()->student_ref)->delete();

        return back()->with('status', 'Riwayat percakapan dengan asisten dihapus.');
    }

    /** @return Collection<int,ChatMessage> pesan terakhir, urut dari yang terlama */
    private function recent(string $ref, int $limit): Collection
    {
        return ChatMessage::where('student_ref', $ref)->latest('id')->limit($limit)->get()->reverse()->values();
    }

    /** @return array{role:string,content:string,source:string|null} */
    private function present(ChatMessage $message): array
    {
        return $message->only(['role', 'content', 'source']);
    }
}
