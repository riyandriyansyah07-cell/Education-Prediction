<?php

return [
    // Garam HMAC untuk menyamarkan NIM. Wajib diisi di .env dan tidak memakai APP_KEY.
    'pseudonym_salt' => env('PSEUDONYM_SALT', ''),

    // Pilihan mesin risiko:
    // - "gemini": AI utama (LLM) dengan Structured JSON Output + guardrail rumus resmi FTII UHAMKA;
    //             otomatis jatuh ke model aturan PHP (RiskModel) bila API key kosong atau gagal.
    // - "rule":   Model aturan berbobot murni di PHP (App\Support\RiskModel).
    'engine' => env('RISK_ENGINE', 'gemini'),

    // Konfigurasi opsional layanan ML Python (hanya dipakai saat RISK_ENGINE=http)
    'service_url' => env('RISK_SERVICE_URL', 'http://127.0.0.1:8001'),
    'service_token' => env('RISK_SERVICE_TOKEN', ''),
    'service_timeout' => (int) env('RISK_SERVICE_TIMEOUT', 3),
    'train_timeout' => (int) env('RISK_TRAIN_TIMEOUT', 120),

    // Target evaluasi kalibrasi ambang batas (NFR-02). Versi model hanya bisa diaktifkan bila keduanya terpenuhi.
    'target_macro_f1' => 0.70,
    'target_recall_high' => 0.80,

    'import_max_kb' => 2048,

    // Kode akses pendaftaran khusus dosen/staf (/daftar-dpa); ubah kapan saja lewat .env
    'staff_invite_code' => env('STAFF_INVITE_CODE', 'FTII-DPA-2026'),
];
