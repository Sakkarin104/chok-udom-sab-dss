<?php
/**
 * includes/forecast_functions.php
 * ----------------------------------------------------------
 * ฟังก์ชันล้วน (pure functions) สำหรับหน้าพยากรณ์ล่วงหน้า (public/forecast.php)
 * ไม่มี SQL และไม่มี HTML ในไฟล์นี้ — รับ array ตัวเลขเข้า คืน array ตัวเลขออก
 * เพื่อให้แยกส่วน "คิดเลข" ออกจาก "ดึงข้อมูล/แสดงผล" อย่างชัดเจน
 *
 * แนวคิดโมเดล: ทุกฟังก์ชัน forecastXxx() รับ $history (array ค่าตามลำดับเวลา
 * เก่า->ใหม่ ไม่มี key เดือน) และ $horizon (จำนวนเดือนที่จะพยากรณ์ล่วงหน้า)
 * คืนค่าเป็น array ความยาว $horizon (หรือ null ถ้าโมเดลนั้นใช้กับข้อมูลนี้ไม่ได้
 * เช่น seasonal_naive ที่ข้อมูลย้อนหลังไม่พอ 12 เดือน)
 * ----------------------------------------------------------
 */

// ============================================================
// ข้อมูลเกี่ยวกับโมเดล (ชื่อ/คำอธิบาย) — ใช้แสดงในตารางเปรียบเทียบ
// ============================================================

/** ชื่อโมเดลสั้นๆ ภาษาไทย ใช้เป็นหัวข้อ/ป้ายกำกับ */
function forecastModelLabels(): array
{
    return [
        'naive' => 'ค่าเดือนล่าสุด',
        'moving_average_3' => 'ค่าเฉลี่ยเคลื่อนที่ 3 เดือน',
        'ses' => 'เรียบเลขชี้กำลัง (SES)',
        'seasonal_naive' => 'เดือนเดียวกันปีก่อน',
        'linear_trend' => 'เส้นแนวโน้มเชิงเส้น',
    ];
}

/** คำอธิบายภาษาไทย 1 บรรทัดต่อโมเดล ใช้แสดงในตารางเปรียบเทียบ */
function forecastModelDescriptions(): array
{
    return [
        'naive' => 'ใช้ค่าของเดือนล่าสุดเป็นค่าพยากรณ์ของทุกเดือนข้างหน้า',
        'moving_average_3' => 'เฉลี่ยค่าของ 3 เดือนล่าสุดเป็นค่าพยากรณ์',
        'ses' => 'เรียบค่าด้วยเลขชี้กำลัง โดยเลือกค่า alpha (0.1-0.9) ที่คลาดเคลื่อนน้อยสุดจากข้อมูลฝึกของรอบนั้น',
        'seasonal_naive' => 'ใช้ค่าของเดือนเดียวกันในปีก่อนเป็นค่าพยากรณ์ (ต้องมีข้อมูลย้อนหลังครบ 12 เดือน)',
        'linear_trend' => 'ลากเส้นแนวโน้มเชิงเส้นด้วยวิธี least squares จากข้อมูลทั้งหมดแล้วต่อเส้นไปข้างหน้า',
    ];
}

/** รายชื่อ key ของโมเดลทั้งหมด (ลำดับเดียวกับที่จะแสดงในตาราง) */
function forecastModelKeys(): array
{
    return array_keys(forecastModelLabels());
}

// ============================================================
// เครื่องมือเกี่ยวกับเดือน (string รูปแบบ 'YYYY-MM')
// ============================================================

/** บวก/ลบจำนวนเดือนจาก key เดือน เช่น forecastAddMonths('2026-11', 2) -> '2027-01' */
function forecastAddMonths(string $monthKey, int $delta): string
{
    [$year, $month] = array_map('intval', explode('-', $monthKey));
    $totalMonths = $year * 12 + ($month - 1) + $delta;
    $newYear = intdiv($totalMonths, 12);
    $newMonth = $totalMonths % 12;
    if ($newMonth < 0) {
        $newMonth += 12;
        $newYear--;
    }
    return sprintf('%04d-%02d', $newYear, $newMonth + 1);
}

/**
 * buildContinuousMonthlySeries()
 * เติมเดือนที่ไม่มีข้อมูลด้วย 0 ตั้งแต่ $firstMonth ถึง $lastMonth (รวมปลายทั้งสองข้าง)
 * $valuesByMonth: ['YYYY-MM' => number, ...] ไม่ต้องครบทุกเดือน
 * คืนค่า array เรียงตามเวลา key เป็น 'YYYY-MM' value เป็น float
 */
function buildContinuousMonthlySeries(array $valuesByMonth, string $firstMonth, string $lastMonth): array
{
    $series = [];
    $cursor = $firstMonth;
    $guard = 0; // กันลูปไม่จบถ้าข้อมูลเดือนผิดรูปแบบ
    while ($guard <= 2400) {
        $series[$cursor] = isset($valuesByMonth[$cursor]) ? (float) $valuesByMonth[$cursor] : 0.0;
        if ($cursor === $lastMonth) {
            break;
        }
        $cursor = forecastAddMonths($cursor, 1);
        $guard++;
    }
    return $series;
}

// ============================================================
// โมเดลพยากรณ์ทั้ง 5 แบบ
// ============================================================

/** ค่าเดือนล่าสุด (naive) */
function forecastNaive(array $history, int $horizon): array
{
    $last = empty($history) ? 0.0 : (float) end($history);
    return array_fill(0, $horizon, $last);
}

/** ค่าเฉลี่ยเคลื่อนที่ 3 เดือนล่าสุด (ถ้ามีน้อยกว่า 3 เดือน เฉลี่ยเท่าที่มี) */
function forecastMovingAverage3(array $history, int $horizon): array
{
    $n = count($history);
    if ($n === 0) {
        return array_fill(0, $horizon, 0.0);
    }
    $window = array_slice($history, max(0, $n - 3));
    $average = array_sum($window) / count($window);
    return array_fill(0, $horizon, $average);
}

/** ระดับ SES (exponential smoothing) ของทุกจุดในอนุกรม สำหรับค่า alpha ที่กำหนด */
function sesLevelsForAlpha(array $history, float $alpha): array
{
    $levels = [];
    $levels[0] = (float) $history[0];
    $n = count($history);
    for ($t = 1; $t < $n; $t++) {
        $levels[$t] = $alpha * (float) $history[$t] + (1 - $alpha) * $levels[$t - 1];
    }
    return $levels;
}

/** ค่าคลาดเคลื่อนเฉลี่ย (MAE) แบบ 1 ก้าวในข้อมูลฝึกเอง ของ SES ที่ค่า alpha ที่กำหนด */
function sesInSampleMae(array $history, float $alpha): float
{
    $n = count($history);
    if ($n < 2) {
        return 0.0;
    }
    $levels = sesLevelsForAlpha($history, $alpha);
    $errorSum = 0.0;
    for ($t = 1; $t < $n; $t++) {
        // ค่าพยากรณ์ของเดือน t (1 ก้าวล่วงหน้า) = ระดับที่ประมาณไว้ ณ สิ้นเดือน t-1
        $errorSum += abs((float) $history[$t] - $levels[$t - 1]);
    }
    return $errorSum / ($n - 1);
}

/**
 * simple exponential smoothing — เลือก alpha จาก 0.1 ถึง 0.9 (ขั้นละ 0.1) ที่ให้
 * ค่าคลาดเคลื่อนต่ำสุดบนข้อมูลที่ใช้ฝึก ($history) แล้วใช้ระดับล่าสุดเป็นค่าพยากรณ์
 * คงที่ทุกเดือนข้างหน้า (SES แบบไม่มีเทรนด์)
 */
function forecastSimpleExponentialSmoothing(array $history, int $horizon): array
{
    $n = count($history);
    if ($n === 0) {
        return array_fill(0, $horizon, 0.0);
    }
    if ($n === 1) {
        return array_fill(0, $horizon, (float) $history[0]);
    }

    $bestAlpha = 0.1;
    $bestMae = null;
    for ($step = 1; $step <= 9; $step++) {
        $alpha = $step / 10;
        $mae = sesInSampleMae($history, $alpha);
        if ($bestMae === null || $mae < $bestMae) {
            $bestMae = $mae;
            $bestAlpha = $alpha;
        }
    }

    $levels = sesLevelsForAlpha($history, $bestAlpha);
    $lastLevel = $levels[$n - 1];
    return array_fill(0, $horizon, $lastLevel);
}

/**
 * เดือนเดียวกันของปีก่อน (seasonal naive) — ใช้ได้เมื่อมีข้อมูลย้อนหลังอย่างน้อย
 * 12 เดือน ไม่เช่นนั้นคืน null (ให้ผู้เรียกตัดโมเดลนี้ออกจากการเปรียบเทียบ)
 */
function forecastSeasonalNaive(array $history, int $horizon): ?array
{
    $n = count($history);
    if ($n < 12) {
        return null;
    }
    $result = [];
    for ($h = 0; $h < $horizon; $h++) {
        $index = $n + $h - 12; // ตำแหน่งของ "เดือนเดียวกันปีก่อน" เทียบกับเดือนอนาคตที่ h
        $result[] = $index >= 0 && $index < $n ? (float) $history[$index] : (float) end($history);
    }
    return $result;
}

/** เส้นแนวโน้มเชิงเส้น (least squares) จากทั้งอนุกรม แล้วต่อเส้นไปข้างหน้า */
function forecastLinearTrend(array $history, int $horizon): array
{
    $n = count($history);
    if ($n === 0) {
        return array_fill(0, $horizon, 0.0);
    }
    if ($n === 1) {
        return array_fill(0, $horizon, (float) $history[0]);
    }

    $sumX = 0.0;
    $sumY = 0.0;
    $sumXY = 0.0;
    $sumXX = 0.0;
    foreach ($history as $i => $value) {
        $x = (float) $i;
        $y = (float) $value;
        $sumX += $x;
        $sumY += $y;
        $sumXY += $x * $y;
        $sumXX += $x * $x;
    }

    $denominator = $n * $sumXX - $sumX * $sumX;
    if ($denominator == 0.0) {
        $slope = 0.0;
        $intercept = $sumY / $n;
    } else {
        $slope = ($n * $sumXY - $sumX * $sumY) / $denominator;
        $intercept = ($sumY - $slope * $sumX) / $n;
    }

    $result = [];
    for ($h = 0; $h < $horizon; $h++) {
        $x = (float) ($n + $h);
        $result[] = $intercept + $slope * $x;
    }
    return $result;
}

/** เรียกโมเดลตาม key คืน null ถ้าโมเดลนั้นใช้กับข้อมูลที่ให้มาไม่ได้ */
function forecastRunModel(string $modelKey, array $history, int $horizon): ?array
{
    switch ($modelKey) {
        case 'naive':
            return forecastNaive($history, $horizon);
        case 'moving_average_3':
            return forecastMovingAverage3($history, $horizon);
        case 'ses':
            return forecastSimpleExponentialSmoothing($history, $horizon);
        case 'seasonal_naive':
            return forecastSeasonalNaive($history, $horizon);
        case 'linear_trend':
            return forecastLinearTrend($history, $horizon);
        default:
            return null;
    }
}

// ============================================================
// การทดสอบย้อนหลัง (backtest) แบบ rolling ทีละเดือน
// ============================================================

/**
 * backtestForecastModels()
 * ทดสอบย้อนหลังแบบ rolling ทีละเดือน บน $testMonths เดือนล่าสุดของ $series
 * (array ค่าตามลำดับเวลา ไม่มี key เดือน) — แต่ละเดือนที่ทดสอบ ใช้เฉพาะข้อมูล
 * ก่อนเดือนนั้นพยากรณ์ 1 เดือนล่วงหน้าแล้วเทียบกับค่าจริง
 * นับเฉพาะโมเดลที่พยากรณ์ได้ครบทุกเดือนทดสอบ (เพื่อเทียบกันอย่างเป็นธรรม — เช่น
 * seasonal_naive จะถูกตัดออกถ้าช่วงข้อมูลฝึกบางรอบยังไม่ครบ 12 เดือน)
 * คืนค่า ['mae_by_model' => [...], 'best_model' => string|null]
 */
function backtestForecastModels(array $series, int $testMonths): array
{
    $n = count($series);
    $modelKeys = forecastModelKeys();
    $errorsByModel = array_fill_keys($modelKeys, []);

    $startIndex = max(0, $n - $testMonths);
    for ($i = $startIndex; $i < $n; $i++) {
        $trainHistory = array_slice($series, 0, $i);
        $actualValue = (float) $series[$i];
        foreach ($modelKeys as $modelKey) {
            $forecast = forecastRunModel($modelKey, $trainHistory, 1);
            if ($forecast === null) {
                continue;
            }
            $errorsByModel[$modelKey][] = abs($actualValue - $forecast[0]);
        }
    }

    $testedCount = $n - $startIndex;
    $maeByModel = [];
    foreach ($modelKeys as $modelKey) {
        if (count($errorsByModel[$modelKey]) === $testedCount && $testedCount > 0) {
            $maeByModel[$modelKey] = array_sum($errorsByModel[$modelKey]) / $testedCount;
        }
    }

    $bestModel = null;
    $bestMae = null;
    foreach ($maeByModel as $modelKey => $mae) {
        if ($bestMae === null || $mae < $bestMae) {
            $bestMae = $mae;
            $bestModel = $modelKey;
        }
    }

    return [
        'mae_by_model' => $maeByModel,
        'best_model' => $bestModel,
    ];
}

/**
 * forecastPipeline()
 * ขั้นตอนเต็ม สำหรับอนุกรมเดียว: เช็คจำนวนเดือนขั้นต่ำ -> backtest เลือกโมเดล ->
 * พยากรณ์ล่วงหน้าด้วยโมเดลที่ชนะ -> แปะชื่อเดือนของค่าพยากรณ์
 * $values: array ค่าตามลำดับเวลาทั้งหมดที่มี (ไม่มี key เดือน)
 * $lastMonth: key เดือนล่าสุดที่มีข้อมูลจริง (รูปแบบ 'YYYY-MM') ใช้ตั้งชื่อเดือนพยากรณ์
 */
function forecastPipeline(
    array $values,
    string $lastMonth,
    int $testMonths = 12,
    int $minMonthsRequired = 15,
    int $horizon = 3
): array {
    $n = count($values);
    if ($n < $minMonthsRequired) {
        return [
            'sufficient' => false,
            'months_available' => $n,
            'months_required' => $minMonthsRequired,
        ];
    }

    $backtest = backtestForecastModels($values, $testMonths);
    $bestModel = $backtest['best_model'];
    if ($bestModel === null) {
        return [
            'sufficient' => false,
            'months_available' => $n,
            'months_required' => $minMonthsRequired,
        ];
    }

    $forecastValues = forecastRunModel($bestModel, $values, $horizon);
    $mae = $backtest['mae_by_model'][$bestModel];

    $forecastMonths = [];
    for ($h = 1; $h <= $horizon; $h++) {
        $forecastMonths[] = forecastAddMonths($lastMonth, $h);
    }

    return [
        'sufficient' => true,
        'months_available' => $n,
        'months_required' => $minMonthsRequired,
        'best_model' => $bestModel,
        'mae_by_model' => $backtest['mae_by_model'],
        'mae' => $mae,
        'forecast_values' => $forecastValues,
        'forecast_months' => $forecastMonths,
    ];
}

// ============================================================
// เครื่องมือคำนวณสเกลกราฟแท่ง (ใช้ค่า % ความสูง/ความกว้างคืนให้ไปใส่ inline style)
// ============================================================

/**
 * computeSimpleBarScale()
 * สเกลทางเดียว (ค่าไม่ติดลบทั้งหมด) — คืน % ความสูงของแต่ละค่า เทียบกับค่าสูงสุด
 * ในชุดข้อมูลเดียวกัน (สเกลเดียวกันทั้งกราฟ)
 */
function computeSimpleBarScale(array $values): array
{
    $max = !empty($values) ? max($values) : 0;
    $percents = [];
    foreach ($values as $value) {
        $percents[] = $max > 0 ? ($value / $max) * 100 : 0;
    }
    return $percents;
}

/**
 * computeDivergingBarScale()
 * สเกลสองทาง (ค่ามีทั้งบวกและลบ) แบบเดียวกับ profit-trend ใน dashboard.php:
 * แกนเหนือเส้นฐานสูงคงที่ $aboveBoxPx แทนค่าสูงสุดทั้งชุด (บวกหรือลบก็ตาม)
 * แกนใต้เส้นฐานสูงตามสัดส่วน (ขาดทุนมากสุด/ค่ามากสุดทั้งชุด) ถ้าไม่มีค่าติดลบเลย
 * จะได้ความสูง 0 (ไม่เผื่อพื้นที่) — คืน ['above_box_px','below_box_px','percents' => [
 * ['zone' => 'above'|'below', 'percent' => float], ...] ]
 */
function computeDivergingBarScale(array $values, float $aboveBoxPx): array
{
    $aboveValues = [];
    $belowMagnitudes = [];
    foreach ($values as $value) {
        if ($value >= 0) {
            $aboveValues[] = $value;
        } else {
            $belowMagnitudes[] = abs($value);
        }
    }
    $aboveMax = !empty($aboveValues) ? max($aboveValues) : 0;
    $belowMax = !empty($belowMagnitudes) ? max($belowMagnitudes) : 0;
    $globalMax = max($aboveMax, $belowMax);

    $belowBoxPx = $globalMax > 0 ? $aboveBoxPx * ($belowMax / $globalMax) : 0.0;

    $percents = [];
    foreach ($values as $value) {
        if ($value >= 0) {
            $percents[] = [
                'zone' => 'above',
                'percent' => $globalMax > 0 ? ($value / $globalMax) * 100 : 0,
            ];
        } else {
            $percents[] = [
                'zone' => 'below',
                'percent' => $belowMax > 0 ? (abs($value) / $belowMax) * 100 : 0,
            ];
        }
    }

    return [
        'above_box_px' => $aboveBoxPx,
        'below_box_px' => $belowBoxPx,
        'percents' => $percents,
    ];
}
