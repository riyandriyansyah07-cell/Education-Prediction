<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pemilik percakapan kini mahasiswa (student_ref) atau DPA (dpa_id), tepat salah satu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('student_ref', 64)->nullable()->change();
            $table->foreignId('dpa_id')->nullable()->after('student_ref')->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('chat_messages')->whereNotNull('dpa_id')->delete();
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dpa_id');
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('student_ref', 64)->nullable(false)->change();
        });
    }
};
