<?php

namespace App\Support;

use App\Models\AcademicRecord;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Penyamaran dua arah untuk chatbot (Zero-PII):
 * - mask(): nama, NIM, email, telepon, dan nama mata kuliah diganti kode sebelum dikirim ke LLM.
 * - unmask(): kode mata kuliah dan mahasiswa pada jawaban LLM dikembalikan menjadi nama aslinya.
 */
final class ChatMasker
{
    private const STOPWORDS = ['dan', 'di', 'ke', 'untuk', 'pada', 'dari', 'of', 'and', 'the', 'in'];

    /** Singkatan umum yang tidak boleh dianggap akronim mata kuliah. */
    private const RESERVED = ['uas', 'uts', 'ips', 'ipk', 'sks', 'krs', 'khs', 'dpa', 'pkm', 'nim', 'olu', 'dan', 'ini', 'itu', 'ada', 'apa', 'aku', 'kan', 'mau', 'gak', 'tak', 'bisa'];

    /** Label untuk nama yang cocok dengan lebih dari satu orang. */
    public const AMBIGUOUS_NAME = '[nama ganda]';

    /** Nama orang yang juga kata sehari-hari; hanya disamarkan bila diawali kapital. */
    private const COMMON_WORD_NAMES = ['ada', 'adil', 'amal', 'bagus', 'baik', 'bintang', 'bulan', 'bunga', 'cahaya', 'damai', 'dini', 'hasil', 'ilmu', 'iman', 'indah', 'jaya', 'mulia', 'ramai', 'rapi', 'sehat', 'setia', 'tegar', 'teguh', 'utama'];

    /** @var array<string,string> alias => nama asli */
    private array $names = [];

    /** @var array<string,string> nama ternormalisasi => alias */
    private array $aliases = [];

    /** @var array<string,string> pola regex => alias, dari frasa terpanjang */
    private array $patterns = [];

    /** @var array<string,string> pola regex => label orang, dari frasa terpanjang */
    private array $peoplePatterns = [];

    /**
     * @param  Collection<int,AcademicRecord>  $records  urut dari semester terbaru
     * @param  list<array{name:string,alias:string,display:string,nim?:string}>  $people
     * @param  bool  $casual  kenali juga nama panggilan yang ditulis huruf kecil
     * @param  array<string,string>  $labels  pengganti label umum pada jawaban, mis. "[nomor]"
     */
    private function __construct(Collection $records, private array $people, bool $casual, private array $labels)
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
        $this->buildPeoplePatterns($casual);
    }

    /** @param Collection<int,AcademicRecord> $records */
    public static function forStudent(Collection $records, User $user): self
    {
        $dpa = $user->dpa?->name;
        $people = [['name' => $user->name, 'alias' => '[nama]', 'display' => explode(' ', trim($user->name))[0]]];
        if ($dpa !== null) {
            $people[] = ['name' => $dpa, 'alias' => '[dosen]', 'display' => $dpa];
        }

        return new self($records, $people, false, ['[dosen]' => 'DPA kamu', '[nomor]' => 'nomormu', '[email]' => 'emailmu']);
    }

    /**
     * Setiap mahasiswa bimbingan mendapat kode MHS-1, MHS-2, dst sesuai urutan $students.
     *
     * @param  Collection<int,AcademicRecord>  $records  nilai seluruh mahasiswa bimbingan
     * @param  Collection<int,User>  $students
     */
    public static function forDpa(Collection $records, User $dpa, Collection $students): self
    {
        $sameName = $students->countBy(fn (User $s) => mb_strtolower($s->name));
        $people = $students->values()->map(fn (User $s, int $i) => [
            'name' => $s->name,
            'alias' => 'MHS-'.($i + 1),
            'display' => $s->name.($sameName[mb_strtolower($s->name)] > 1 ? " ({$s->username})" : ''),
            'nim' => (string) $s->username,
        ])->all();
        $people[] = ['name' => $dpa->name, 'alias' => '[dosen]', 'display' => 'Anda'];

        return new self($records, $people, true, ['[nomor]' => 'nomor tersebut', '[email]' => 'email tersebut']);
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

        foreach ($this->people as $p) {
            if (($p['nim'] ?? '') !== '') {
                $text = (string) preg_replace('/(?<!\d)'.preg_quote($p['nim'], '/').'(?!\d)/', $p['alias'], $text);
            }
        }

        $text = (string) preg_replace('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', '[email]', $text);
        $text = (string) preg_replace('/(?<!\d)(?:\+?62|0)8\d{1,2}[\s\-]?\d{3,4}[\s\-]?\d{3,5}(?!\d)/', '[nomor]', $text);
        $text = (string) preg_replace('/(?<!\d)\d{8,}(?!\d)/', '[nomor]', $text);

        foreach ($this->peoplePatterns as $pattern => $label) {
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

        $people = array_column($this->people, 'display', 'alias');
        $text = (string) preg_replace_callback(
            '/\bMHS-\d{1,3}\b/u',
            fn (array $m) => $people[$m[0]] ?? 'mahasiswa tersebut',
            $text
        );

        return strtr($text, $people + $this->labels + ['[nama]' => 'kamu', self::AMBIGUOUS_NAME => 'nama itu']);
    }

    /**
     * Alias mata kuliah ("MK") atau mahasiswa ("MHS") yang disebut pada pesan.
     *
     * @return list<string>
     */
    public function mentioned(string $text, string $prefix = 'MK'): array
    {
        preg_match_all('/\b'.$prefix.'-\d{1,3}\b/u', $this->mask($text), $m);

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

    private function buildPeoplePatterns(bool $casual): void
    {
        $owners = [];
        foreach ($this->people as $p) {
            // Buang gelar di belakang koma dan singkatan bertitik seperti "Dr."
            $core = (string) preg_replace('/\b\p{L}{1,5}\.\s*/u', '', explode(',', $p['name'])[0]);
            $words = preg_split('/\s+/u', mb_strtolower(trim($core)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            for ($i = 0; $i < count($words); $i++) {
                for ($len = 1; $i + $len <= count($words); $len++) {
                    if ($len > 1 || mb_strlen($words[$i]) >= ($casual ? 3 : 4)) {
                        $owners[implode(' ', array_slice($words, $i, $len))][$p['alias']] = true;
                    }
                }
            }
        }
        uksort($owners, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        foreach ($owners as $phrase => $aliases) {
            $phrase = (string) $phrase;
            $body = implode('\s+', array_map(fn ($w) => preg_quote($w, '/'), explode(' ', $phrase)));
            $flags = 'iu';
            // Kata tunggal yang juga kata biasa ("bagus") hanya dianggap nama bila diawali kapital
            if (! str_contains($phrase, ' ') && (! $casual || in_array($phrase, self::COMMON_WORD_NAMES, true))) {
                $body = '(?:'.preg_quote(mb_convert_case($phrase, MB_CASE_TITLE), '/').'|'.preg_quote(mb_strtoupper($phrase), '/').')';
                $flags = 'u';
            }
            $this->peoplePatterns['/(?<!\p{L})'.$body.'(?:nya)?(?!\p{L})/'.$flags] = count($aliases) === 1
                ? (string) array_key_first($aliases)
                : self::AMBIGUOUS_NAME;
        }
    }

    /** @return list<string> */
    private static function words(string $raw): array
    {
        $s = str_replace('&', ' dan ', mb_strtolower($raw));

        return preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
