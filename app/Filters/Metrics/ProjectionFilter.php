<?php

namespace App\Filters\Metrics;

use Carbon\Carbon;
use Illuminate\Support\Collection;

class ProjectionFilter
{
    /**
     * Build a forward-looking, cumulative projection for a tag.
     *
     * A best-fit line is computed over the cumulative historical series and
     * extended across a forward window of the same length. Hypothetical
     * purchases are applied cumulatively from their date onward, so a
     * recurring purchase bends the slope while a one-time purchase shifts the
     * trajectory from its date forward.
     *
     * @param array      $duration  [Carbon $start, Carbon $end] of the historical window
     * @param Collection $data      historical transactions (each exposes ->amount and ->date)
     * @param array      $purchases array of ['amount' => float, 'date' => string]
     * @return array ['m/d' => float] forward cumulative series
     */
    public function handle(array $duration, Collection $data, array $purchases = []): array
    {
        [$rawStart, $rawEnd] = $duration;

        // Normalise to day boundaries: stored transaction dates sit at midnight while the
        // window edges carry the current time-of-day, which would otherwise misbucket the
        // first/last day of the window.
        $start = $rawStart->copy()->startOfDay();
        $end = $rawEnd->copy()->startOfDay();

        $historyDays = max(1, $start->diffInDays($end));

        // 1) Historical per-day totals.
        $perDay = array_fill(0, $historyDays, 0.0);
        $data->each(function ($transaction) use (&$perDay, $start, $historyDays): void {
            $date = $transaction->date instanceof Carbon
                ? $transaction->date
                : Carbon::parse($transaction->date);

            $idx = $start->diffInDays($date->copy()->startOfDay(), false);
            if ($idx >= 0 && $idx < $historyDays) {
                $perDay[$idx] += (float) $transaction->amount;
            }
        });

        // 2) Cumulative historical points (x = day index, y = running total).
        $running = 0.0;
        $points = [];
        for ($i = 0; $i < $historyDays; $i++) {
            $running += $perDay[$i];
            $points[$i] = $running;
        }

        // 3) Least-squares fit over the cumulative points.
        [$slope, $intercept] = $this->bestFit($points);

        // 4) Forward window: same length, starting where history ended.
        $forwardDays = $historyDays;
        $forwardStart = $end->copy();

        // 5) Normalise purchases.
        $parsedPurchases = [];
        foreach ($purchases as $purchase) {
            if (!is_array($purchase) || !isset($purchase['amount'], $purchase['date'])) {
                continue;
            }
            $parsedPurchases[] = [
                'amount' => (float) $purchase['amount'],
                'date' => Carbon::parse($purchase['date'])->startOfDay(),
            ];
        }

        // 6) Forward cumulative series = projected line + cumulative purchase impact.
        $returnedData = [];
        for ($j = 0; $j < $forwardDays; $j++) {
            $x = $historyDays + $j;                 // continue the historical x-axis
            $bucketDate = $forwardStart->copy()->addDays($j);

            $baseline = ($slope * $x) + $intercept;

            $purchaseImpact = 0.0;
            foreach ($parsedPurchases as $p) {
                if ($p['date']->lessThanOrEqualTo($bucketDate)) {
                    $purchaseImpact += $p['amount'];
                }
            }

            $returnedData[$bucketDate->format('m/d')] = round($baseline + $purchaseImpact, 2);
        }

        return $returnedData;
    }

    /**
     * Ordinary least-squares line fit.
     *
     * @param array $points [x => y], x = 0..n-1
     * @return array{0: float, 1: float} [slope, intercept]
     */
    protected function bestFit(array $points): array
    {
        $n = count($points);
        if ($n === 0) {
            return [0.0, 0.0];
        }
        if ($n === 1) {
            return [0.0, (float) reset($points)];
        }

        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumXX = 0.0;
        foreach ($points as $x => $y) {
            $sumX += $x;
            $sumY += $y;
            $sumXY += $x * $y;
            $sumXX += $x * $x;
        }

        $denominator = ($n * $sumXX) - ($sumX * $sumX);
        if ($denominator == 0.0) {
            return [0.0, $sumY / $n];
        }

        $slope = (($n * $sumXY) - ($sumX * $sumY)) / $denominator;
        $intercept = ($sumY - ($slope * $sumX)) / $n;

        return [$slope, $intercept];
    }
}
