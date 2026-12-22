<?php

namespace App\Support;

use App\Models\AcademicRecord;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Penyamaran dua arah untuk chatbot (Zero-PII):
 * - mask(): nama, NIM, email, telepon, dan nama mata kuliah diganti kode sebelum dikirim ke LLM.
 * - unmask(): kode mata kuliah pada jawaban LLM dikembalikan menjadi nama aslinya untuk mahasiswa.
 */
final class ChatMasker
{
    private const STOPWORDS = ['dan', 'di', 'ke', 'untuk', 'pada', 'dari', 'of', 'and', 'the', 'in'];

    /** Singkatan umum yang tidak boleh dianggap akronim mata kuliah. */
    private const RESERVED = ['uas', 'uts', 'ips', 'ipk', 'sks', 'krs', 'khs', 'dpa', 'pkm', 'nim', 'olu', 'dan', 'ini', 'itu', 'ada', 'apa', 'aku', 'kan', 'mau', 'gak', 'tak', 'bisa'];

    /** @var array<string,string> alias => nama asli */
    private array $names = [];

    /** @var array<string,string> nama ternormalisasi => alias */
    private array $aliases = [];

    /** @var array<string,string> pola regex => alias, dari frasa terpanjang */
    private array $patterns = [];

    /** @var list<array{0:string,1:string}> */
    private array $people = [];

    /** @param Collection<int,AcademicRecord> $records urut dari semester terbaru */
    public function __construct(Collection $records, private User $user)
    {
        foreach ($records as $r) {
            $key = implode(' ', self::words((string) $r->course_name));
            if ($key !== '' && ! isset($this->aliases[$key])) {
                $alias = 'MK-'.(count($this->aliases) + 1);
                $this->aliases[$key] = $alias;
                $this->names[$alias] = (string) $r->course_name;
            }
        }
        $this->buildCoursePatterns($records);
        $this->buildPeoplePatterns();
    }

    public function alias(string $courseName): string
    {
        return $this->aliases[implode(' ', self::words($courseName))] ?? 'MK-?';
    }

    public function mask(string $text): string
    {
        foreach ($this->patterns as $pattern => $alias) {
            $text = (string) preg_replace($pattern, $alias, $text);
        }

        $text = (string) preg_replace('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', '[email]', $text);
        $text = (string) preg_replace('/(?<!\d)(?:\+?62|0)8\d{1,2}[\s\-]?\d{3,4}[\s\-]?\d{3,5}(?!\d)/', '[nomor]', $text);
        $text = (string) preg_replace('/(?<!\d)\d{8,}(?!\d)/', '[nomor]', $text);

        foreach ($this->people as [$pattern, $label]) {
            $text = (string) preg_replace($pattern, $label, $text);
        }

        return $text;
    }

    public function unmask(string $text): string
    {
        $text = (string) preg_replace_callback(
            '/\bMK-\d{1,3}\b/u',
            fn (array $m) => $this->names[$m[0]] ?? 'mata kuliah tersebut',
            $text
        );

        return str_replace(
            ['[nama]', '[dosen]', '[nomor]', '[email]'],
            [explode(' ', trim($this->user->name))[0], $this->user->dpa->name ?? 'DPA kamu', 'nomormu', 'emailmu'],
            $text
        );
    }

    /**
     * Alias mata kuliah yang disebut pada pesan mahasiswa.
     *
     * @return list<string>
     */
    public function mentioned(string $text): array
    {
        preg_match_all('/\bMK-\d{1,3}\b/u', $this->mask($text), $m);

        return array_values(array_unique($m[0]));
    }

    private function buildCoursePatterns(Collection $records): void
    {
        $phrases = [];
        $owners = [];

        foreach ($this->aliases as $name => $alias) {
            $words = explode(' ', $name);
            $count = count($words);

            // Potongan nama minimal dua kata, mis. "basis data" untuk "Sistem Basis Data"
            for ($len = 2; $len < $count; $len++) {
                for ($i = 0; $i + $len <= $count; $i++) {
                    $gram = array_slice($words, $i, $len);
                    if (in_array($gram[0], self::STOPWORDS, true) || in_array($gram[$len - 1], self::STOPWORDS, true)) {
                        continue;
                    }
                    $owners[implode(' ', $gram)][$alias] = true;
                }
            }

            // Akronim, mis. "RPL" untuk "Rekayasa Perangkat Lunak"
            $significant = array_values(array_diff($words, self::STOPWORDS));
            $acronym = implode('', array_map(fn ($w) => mb_substr($w, 0, 1), $significant));
            if (mb_strlen($acronym) >= 3 && ! in_array($acronym, self::RESERVED, true)) {
                $owners[$acronym][$alias] = true;
            }
        }

        // Potongan nama dan akronim hanya dipakai bila menunjuk tepat satu mata kuliah
        foreach ($owners as $phrase => $aliases) {
            if (count($aliases) === 1) {
                $phrases[$phrase] = (string) array_key_first($aliases);
            }
        }
        foreach ($records as $r) {
            $code = trim((string) $r->course_code);
            if (mb_strlen($code) >= 4) {
                $phrases[implode(' ', self::words($code))] ??= $this->alias((string) $r->course_name);
            }
        }
        foreach ($this->aliases as $name => $alias) {
            $phrases[$name] = $alias;
        }

        uksort($phrases, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        foreach ($phrases as $phrase => $alias) {
            $body = implode('[\s\-&.,\/()]+', array_map(
                fn ($w) => $w === 'dan' ? '(?:dan|&)' : preg_quote($w, '/'),
                explode(' ', (string) $phrase)
            ));
            // "Interaksi Manusia & Komputer" setara dengan "Interaksi Manusia dan Komputer"
            $body = str_replace('[\s\-&.,\/()]+(?:dan|&)[\s\-&.,\/()]+', '\s*(?:dan|&)\s*', $body);
            $this->patterns['/(?<![\p{L}\p{N}])'.$body.'(?:nya|ku|mu)?(?![\p{L}\p{N}])/iu'] = $alias;
        }
    }

    private function buildPeoplePatterns(): void
    {
        foreach ([[$this->user->name, '[nama]'], [$this->user->dpa?->name, '[dosen]']] as [$name, $label]) {
            // Buang gelar di belakang koma dan singkatan bertitik seperti "Dr."
            $core = trim((string) preg_replace('/\b\p{L}{1,5}\.\s*/u', '', explode(',', (string) $name)[0]));
            if ($core === '') {
                continue;
            }
            $this->people[] = ['/(?<!\p{L})'.preg_quote($core, '/').'(?!\p{L})/iu', $label];
            foreach (preg_split('/\s+/u', $core) ?: [] as $part) {
                // Nama panggilan hanya disamarkan bila diawali kapital agar kata biasa ("bagus") tidak ikut berubah
                if (mb_strlen($part) >= 4) {
                    $this->people[] = ['/(?<!\p{L})'.preg_quote($part, '/').'(?!\p{L})/u', $label];
                }
            }
        }
    }

    /** @return list<string> */
    private static function words(string $raw): array
    {
        $s = str_replace('&', ' dan ', mb_strtolower($raw));

        return preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
