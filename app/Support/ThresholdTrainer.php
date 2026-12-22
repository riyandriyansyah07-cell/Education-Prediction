<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Menguji model aturan dengan ambang resmi 2,5 dan 5,0 pada data uji yang terpisah
 * (30% setelah pengacakan deterministik).
 * Pembagian yang sama dikirim ke layanan model ML, sehingga kedua model diuji pada data uji yang sama.
 */
final class ThresholdTrainer
{
    /**
     * @param  list<array>  $rows
     * @return array{0:list<array>,1:list<array>} [data latih, data uji]
     */
    public static function split(array $rows, ?int $seed = 2026): array
    {
        $items = array_values($rows);

        // C3: Acak secara deterministik sebelum pembagian 7-dari-10 agar urutan waktu tidak menimbulkan bias.
        if ($seed !== null && count($items) > 1) {
            mt_srand($seed);
            shuffle($items);
            mt_srand();
        }

        $train = [];
        $test = [];
        foreach ($items as $i => $row) {
            if ($i % 10 < 7) {
                $train[] = $row;
            } else {
                $test[] = $row;
            }
        }
        if (count($train) < 30 || count($test) < 10) {
            throw new InvalidArgumentException('Data historis terlalu sedikit. Minimal 100 baris agar ada data latih dan data uji.');
        }

        return [$train, $test];
    }

    /**
     * @param  list<array{attendance:float,ips:float,failed_ratio:float,ips_delta:float,label:string}>  $rows
     * @return array{params:array{sedang:float,tinggi:float},metrics:array,train_rows:int,test_rows:int}
     */
    public static function fit(array $rows): array
    {
        return self::fitOn(...self::split($rows));
    }

    /** @return array{params:array{sedang:float,tinggi:float},metrics:array,train_rows:int,test_rows:int} */
    public static function fitOn(array $train, array $test): array
    {
        return [
            'params' => RiskModel::DEFAULT_THRESHOLDS,
            'metrics' => self::evaluate(self::scored($test), RiskModel::DEFAULT_THRESHOLDS),
            'train_rows' => count($train),
            'test_rows' => count($test),
        ];
    }

    /** @param list<array> $rows baris dengan kunci score dan label */
    public static function evaluate(array $rows, array $thresholds): array
    {
        $actual = [];
        $predicted = [];
        foreach ($rows as $r) {
            $actual[] = $r['label'];
            $predicted[] = RiskModel::classify($r['score'], $thresholds);
        }

        return Metrics::evaluate($actual, $predicted);
    }

    private static function scored(array $rows): array
    {
        return array_map(fn (array $r) => $r + ['score' => RiskModel::score($r)], $rows);
    }
}
