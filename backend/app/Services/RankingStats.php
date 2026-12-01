<?php

namespace App\Services;

/** Small scoring helpers shared by the matching backtests. */
class RankingStats
{
    /**
     * Probability that a random positive outranks a random negative (Mann-Whitney U).
     * 0.5 is a coin flip, 1.0 is perfect. Null when one class is missing.
     *
     * @param  list<array{float, bool}>  $scored
     */
    public static function auc(array $scored): ?float
    {
        $positives = count(array_filter($scored, fn ($s) => $s[1]));
        $negatives = count($scored) - $positives;

        if ($positives === 0 || $negatives === 0) {
            return null;
        }

        usort($scored, fn ($a, $b) => $a[0] <=> $b[0]);

        $rankSum = 0.0;
        $i = 0;
        $n = count($scored);
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n && $scored[$j + 1][0] == $scored[$i][0]) {
                $j++;
            }
            $avgRank = ($i + $j) / 2 + 1; // ties share the average rank
            for ($k = $i; $k <= $j; $k++) {
                if ($scored[$k][1]) {
                    $rankSum += $avgRank;
                }
            }
            $i = $j + 1;
        }

        return round(($rankSum - $positives * ($positives + 1) / 2) / ($positives * $negatives), 4);
    }

    /**
     * Hit rate among the 25% the model was most confident about.
     *
     * @param  list<array{float, bool}>  $scored
     */
    public static function topQuarterRate(array $scored): ?float
    {
        if (count($scored) < 4) {
            return null;
        }

        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);
        $top = array_slice($scored, 0, (int) ceil(count($scored) / 4));

        return round(count(array_filter($top, fn ($s) => $s[1])) / count($top), 4);
    }
}
