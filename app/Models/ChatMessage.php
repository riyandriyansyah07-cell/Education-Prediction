<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Riwayat percakapan mahasiswa (student_ref) atau DPA (dpa_id) dengan chatbot. Hanya pemiliknya yang bisa membuka. */
class ChatMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    /** Jawaban disusun LLM (Gemini/DeepSeek). */
    public const SOURCE_AI = 'ai';

    /** Jawaban cadangan dari data & aturan sistem saat LLM tidak tersedia. */
    public const SOURCE_RULE = 'aturan';

    /** Pesan dukungan tetap saat ada yang menyebut ingin menyakiti diri. */
    public const SOURCE_SUPPORT = 'bantuan';

    protected $guarded = [];
}
