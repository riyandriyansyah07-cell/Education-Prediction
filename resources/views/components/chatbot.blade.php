{{-- Chatbot untuk mahasiswa dan DPA. Riwayat dimuat saat panel pertama kali dibuka. --}}
@props(['user'])
@php
    $isDpa = $user->isDpa();
    $prefix = $isDpa ? 'dpa' : 'mhs';
    $openStudent = $isDpa && request()->routeIs('dpa.bimbingan.show') ? request()->route('student') : null;
@endphp
<style>
    .cb-launch {
        position: fixed;
        right: max(1.25rem, env(safe-area-inset-right));
        bottom: calc(1.25rem + env(safe-area-inset-bottom, 0px));
        z-index: 25;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        min-height: 48px;
        padding: 0 1.15rem;
        border: 1px solid var(--accent);
        border-radius: 9999px;
        background: var(--accent);
        color: var(--accent-ink);
        font-size: 0.9rem;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 10px 28px -12px rgba(2, 6, 23, 0.5);
    }
    .cb-launch:hover { background: color-mix(in oklab, var(--accent) 88%, var(--ink)); }
    .cb-launch[aria-expanded='true'] { visibility: hidden; }

    .cb-panel {
        position: fixed;
        right: 1.25rem;
        bottom: 1.25rem;
        z-index: 45;
        display: flex;
        flex-direction: column;
        width: 400px;
        height: min(620px, calc(100dvh - 2.5rem));
        border: 1px solid var(--line-strong);
        border-radius: 18px;
        background: var(--surface);
        box-shadow: 0 24px 60px -20px rgba(2, 6, 23, 0.45);
        overflow: hidden;
    }
    .cb-panel[hidden] { display: none; }
    .cb-head {
        display: flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.8rem 0.7rem 0.8rem 1.1rem;
        border-bottom: 1px solid var(--line);
    }
    .cb-title { font-size: 0.95rem; font-weight: 600; color: var(--ink); line-height: 1.3; letter-spacing: -0.01em; }
    .cb-sub { font-size: 0.75rem; color: var(--ink-2); line-height: 1.4; }
    .cb-icon-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
        border-radius: 10px;
        color: var(--ink-2);
        cursor: pointer;
    }
    .cb-icon-btn:hover { background: var(--sunken); color: var(--ink); }

    .cb-log {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 1.1rem;
        display: flex;
        flex-direction: column;
        gap: 0.9rem;
    }
    .cb-msg { max-width: 88%; font-size: 0.875rem; line-height: 1.55; overflow-wrap: anywhere; }
    .cb-msg p { margin: 0; white-space: pre-line; }
    .cb-msg-user { align-self: flex-end; padding: 0.55rem 0.85rem; border-radius: 14px 14px 4px 14px; background: var(--accent-soft); color: var(--ink); }
    .cb-msg-assistant { align-self: flex-start; padding: 0.65rem 0.9rem; border-radius: 14px 14px 14px 4px; background: var(--sunken); border: 1px solid var(--line); color: var(--ink); }
    .cb-msg-error { align-self: flex-start; color: var(--bad); }
    .cb-note { margin-top: 0.4rem !important; font-size: 0.72rem; color: var(--ink-2); }

    .cb-starters { display: flex; flex-direction: column; align-items: flex-start; gap: 0.45rem; }
    .cb-starters button {
        padding: 0.5rem 0.85rem;
        border: 1px solid var(--line-strong);
        border-radius: 12px;
        background: var(--surface);
        color: var(--accent);
        font-size: 0.84rem;
        font-weight: 500;
        text-align: left;
        line-height: 1.4;
        cursor: pointer;
    }
    .cb-starters button:hover { background: var(--accent-soft); border-color: var(--accent); }

    .cb-typing { display: inline-flex; gap: 4px; padding: 0.35rem 0; }
    .cb-typing i { width: 6px; height: 6px; border-radius: 50%; background: var(--ink-3); }
    @media (prefers-reduced-motion: no-preference) {
        @keyframes cbDot { 0%, 60%, 100% { opacity: 0.3; } 30% { opacity: 1; } }
        .cb-typing i { animation: cbDot 1.1s infinite; }
        .cb-typing i:nth-child(2) { animation-delay: 0.15s; }
        .cb-typing i:nth-child(3) { animation-delay: 0.3s; }
    }

    .cb-form { padding: 0.75rem 0.85rem calc(0.7rem + env(safe-area-inset-bottom, 0px)); border-top: 1px solid var(--line); }
    .cb-row { display: flex; align-items: flex-end; gap: 0.5rem; }
    .cb-row textarea.input { min-height: 44px; max-height: 120px; padding: 0.6rem 0.85rem; resize: none; }
    .cb-send { width: 44px; height: 44px; min-height: 44px; padding: 0; flex-shrink: 0; border-radius: 12px !important; }
    .cb-send:disabled { opacity: 0.45; cursor: not-allowed; }
    .cb-hint { margin: 0.5rem 0.1rem 0; font-size: 0.72rem; line-height: 1.45; color: var(--ink-2); }

    /* Ruang agar tombol tidak menutupi aksi terbawah halaman */
    main.app-main { padding-bottom: 5rem; }

    @media (max-width: 640px) {
        .cb-panel { inset: 0; width: 100%; height: 100dvh; border: 0; border-radius: 0; }
    }
</style>

<button type="button" class="cb-launch no-print" data-cb-open aria-expanded="false" aria-controls="cb-panel">
    <x-icon name="chat-circle-dots" /> Tanya AI
</button>

<section id="cb-panel" class="cb-panel no-print" role="dialog" aria-labelledby="cb-title" hidden
         data-url="{{ route($prefix.'.chatbot') }}" data-send-url="{{ route($prefix.'.chatbot.kirim') }}" data-token="{{ csrf_token() }}"
         data-student="{{ $openStudent?->id }}"
         data-greeting="{{ $isDpa ? 'Halo! Tanyakan kondisi mahasiswa bimbingan Anda, atau sebutkan nama maupun NIM untuk melihat satu mahasiswa.' : 'Halo! Tanyakan apa saja soal risiko, nilai, kehadiran, atau syarat SKPI kamu.' }}">
    <header class="cb-head">
        <div style="flex:1;min-width:0;">
            <h2 id="cb-title" class="cb-title">{{ $isDpa ? 'Asisten Bimbingan' : 'Asisten Akademik' }}</h2>
            <p class="cb-sub">{{ $isDpa ? 'Menjawab dari data mahasiswa bimbingan Anda' : 'Menjawab dari data akademikmu' }}</p>
        </div>
        <form method="POST" action="{{ route($prefix.'.chatbot.hapus') }}" data-cb-clear hidden
              data-confirm="Hapus seluruh riwayat percakapan dengan asisten? Tindakan ini tidak bisa dibatalkan.">
            @csrf
            @method('DELETE')
            <button type="submit" class="cb-icon-btn" aria-label="Hapus riwayat percakapan" title="Hapus riwayat percakapan"><x-icon name="trash" /></button>
        </form>
        <button type="button" class="cb-icon-btn" data-cb-close aria-label="Tutup asisten" title="Tutup"><x-icon name="x" /></button>
    </header>

    <div class="cb-log" data-cb-log role="log" aria-live="polite" tabindex="0" aria-label="Percakapan"></div>

    <form class="cb-form" data-cb-form>
        <div class="cb-row">
            <textarea class="input" data-cb-input rows="1" maxlength="1000" placeholder="Tulis pertanyaan" aria-label="Pertanyaan untuk asisten"></textarea>
            <button type="submit" class="btn btn-primary cb-send" data-cb-send aria-label="Kirim pertanyaan" disabled><x-icon name="paper-plane-right" /></button>
        </div>
        <p class="cb-hint">{{ $isDpa
            ? 'Jawaban bisa keliru, cek lagi di halaman mahasiswa. NIM, nama mahasiswa bimbingan, dan nama mata kuliah disamarkan sebelum dikirim ke AI.'
            : 'Jawaban bisa keliru, cek lagi di Ringkasan risiko. NIM, nama, dan nama mata kuliahmu disamarkan sebelum dikirim ke AI.' }}</p>
    </form>
</section>

<script>
    (function () {
        var panel = document.getElementById('cb-panel');
        var launch = document.querySelector('[data-cb-open]');
        var log = panel.querySelector('[data-cb-log]');
        var form = panel.querySelector('[data-cb-form]');
        var input = panel.querySelector('[data-cb-input]');
        var send = panel.querySelector('[data-cb-send]');
        var clear = panel.querySelector('[data-cb-clear]');
        var loaded = false;
        var busy = false;

        var NOTES = {
            aturan: 'Jawaban otomatis dari data sistem, AI sedang tidak tersedia.',
        };

        function request(url, options) {
            options = options || {};
            options.credentials = 'same-origin';
            options.headers = {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': panel.dataset.token,
            };

            return fetch(url, options).then(function (res) {
                if (res.ok) return res.json();
                if (res.status === 401 || res.status === 419) throw new Error('Sesi berakhir. Muat ulang halaman lalu masuk lagi.');
                if (res.status === 429) throw new Error('Terlalu banyak pertanyaan. Tunggu sebentar, lalu coba lagi.');
                if (res.status === 422) return res.json().then(function (body) { throw new Error(body.message); });
                throw new Error('Asisten sedang bermasalah. Coba lagi beberapa saat.');
            }, function () {
                throw new Error('Koneksi terputus. Periksa internet, lalu coba lagi.');
            });
        }

        function scrollDown() { log.scrollTop = log.scrollHeight; }

        function bubble(kind, text, note) {
            var el = document.createElement('div');
            el.className = 'cb-msg cb-msg-' + kind;
            var p = document.createElement('p');
            p.textContent = text;
            el.appendChild(p);
            if (note) {
                var small = document.createElement('p');
                small.className = 'cb-note';
                small.textContent = note;
                el.appendChild(small);
            }
            log.appendChild(el);

            return el;
        }

        function render(message) {
            bubble(message.role, message.content, NOTES[message.source]);
            clear.hidden = false;
        }

        function renderStarters(items) {
            bubble('assistant', panel.dataset.greeting);
            var box = document.createElement('div');
            box.className = 'cb-starters';
            box.dataset.cbStarters = '';
            items.forEach(function (text) {
                var b = document.createElement('button');
                b.type = 'button';
                b.textContent = text;
                b.addEventListener('click', function () { ask(text); log.focus({ preventScroll: true }); });
                box.appendChild(b);
            });
            log.appendChild(box);
        }

        function load() {
            log.textContent = '';
            request(panel.dataset.url + (panel.dataset.student ? '?mahasiswa=' + panel.dataset.student : '')).then(function (data) {
                loaded = true;
                log.textContent = '';
                if (data.messages.length) data.messages.forEach(render);
                else renderStarters(data.starters);
                scrollDown();
            }).catch(function (err) { bubble('error', err.message); });
        }

        function syncSend() {
            send.disabled = busy || input.value.trim() === '';
            input.style.height = 'auto';
            input.style.height = Math.min(input.scrollHeight + 2, 120) + 'px';
        }

        function ask(text) {
            text = text.trim();
            if (busy || text === '') return;
            busy = true;
            var starters = log.querySelector('[data-cb-starters]');
            if (starters) starters.hidden = true;
            log.querySelectorAll('.cb-msg-error').forEach(function (el) { el.remove(); });

            var mine = bubble('user', text);
            input.value = '';
            syncSend();

            var typing = document.createElement('div');
            typing.className = 'cb-msg cb-msg-assistant';
            typing.innerHTML = '<span class="cb-typing" aria-hidden="true"><i></i><i></i><i></i></span><span class="sr-only">Asisten sedang menyusun jawaban</span>';
            log.appendChild(typing);
            scrollDown();

            request(panel.dataset.sendUrl, { method: 'POST', body: JSON.stringify({ message: text, student_id: panel.dataset.student || null }) }).then(function (data) {
                typing.remove();
                render(data.reply);
            }).catch(function (err) {
                // Pertanyaan yang gagal dikembalikan ke kolom isian supaya tidak perlu diketik ulang
                typing.remove();
                mine.remove();
                if (starters) starters.hidden = false;
                bubble('error', err.message);
                if (input.value === '') input.value = text;
            }).finally(function () {
                busy = false;
                syncSend();
                scrollDown();
            });
        }

        function toggle(open) {
            panel.hidden = !open;
            launch.setAttribute('aria-expanded', String(open));
            if (!open) { launch.focus(); return; }
            if (!loaded) load();
            scrollDown();
            input.focus();
        }

        launch.addEventListener('click', function () { toggle(true); });
        panel.querySelector('[data-cb-close]').addEventListener('click', function () { toggle(false); });
        panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') toggle(false); });
        input.addEventListener('input', syncSend);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                ask(input.value);
            }
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            ask(input.value);
        });
    })();
</script>
