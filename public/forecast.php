<?php
/**
 * public/forecast.php
 * ----------------------------------------------------------
 * พยากรณ์ล่วงหน้า 3 เดือน สำหรับ 2 อนุกรม:
 *   ก) จำนวนมะพร้าวที่รับ (ลูก/เดือน) จาก garden_deliveries
 *   ข) กำไรประมาณการ (บาท/เดือน) — สูตรเดียวกับ dashboard.php ทุกรายการ
 *      ต่างจาก dashboard.php ตรงที่รวมยอด weekly_settlements ทั้ง confirmed
 *      และ pending (เพราะยอด pending ของเดือนล่าสุดจะทำให้ค่าต่ำผิดปกติ
 *      ถ้าตัดออกเหมือนหน้า dashboard) — คำนวณแยกเป็นเอกเทศในไฟล์นี้ ไม่แก้/ไม่
 *      ย้ายโค้ดจาก dashboard.php
 *
 * ให้ 5 โมเดลแข่งกัน (includes/forecast_functions.php) ทดสอบย้อนหลังแบบ
 * rolling 12 เดือนล่าสุด เลือกโมเดลที่ MAE ต่ำสุดต่ออนุกรม แล้วใช้โมเดลนั้น
 * พยากรณ์ 3 เดือนข้างหน้า
 * ----------------------------------------------------------
 */

// ข้อมูลในระบบนี้เป็นข้อมูลจำลอง (seed_simulation.php) — ไม่ใช่ยอดธุรกิจจริง
const DATA_IS_SIMULATED = true;

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/forecast_functions.php';
require_once __DIR__ . '/../includes/production_model_functions.php';

$pageTitle = 'พยากรณ์ล่วงหน้า';

// ค่าคงที่ของหน้านี้
const FORECAST_HORIZON_MONTHS = 3;
const FORECAST_BACKTEST_MONTHS = 12;
const FORECAST_MIN_MONTHS_REQUIRED = 15;
const FORECAST_CHART_HISTORY_MONTHS = 12;
const FORECAST_CHART_ABOVE_BOX_PX = 175.0;
// ค่าคงที่เดียวกับที่ประกาศไว้ใน public/production-simulator.php (คนละไฟล์
// ต้องประกาศซ้ำ แต่เป็นค่าเดียวกัน ไม่ใช่ค่าใหม่) ใช้ในส่วน "แผน 3 เดือนข้างหน้า"
const FORECAST_PEELER_CAPACITY_PER_DAY = 500; // ลูก/วัน/คนปลอก (ค่าจากเจ้าของธุรกิจ)
const FORECAST_WATER_BAG_PACK_SIZE = 135;     // ใบ/แพ็ค (ค่าจากเจ้าของธุรกิจ)

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="card"><p class="alert alert-error">เชื่อมต่อฐานข้อมูลไม่สำเร็จ: '
        . htmlspecialchars($e->getMessage()) . '</p></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// ===========================================================
// ขั้นที่ 1: หาช่วงเดือนแรก-เดือนสุดท้ายที่มีข้อมูล (รวมทุกตารางที่เกี่ยวข้อง)
// ===========================================================
$dateRangeSources = [
    ['table' => 'garden_deliveries', 'column' => 'delivery_date'],
    ['table' => 'production_days', 'column' => 'work_date'],
    ['table' => 'husk_sales', 'column' => 'sale_date'],
    ['table' => 'shell_sales', 'column' => 'sale_date'],
    ['table' => 'dried_meat_skin_sales', 'column' => 'sale_date'],
    ['table' => 'weekly_settlements', 'column' => 'week_start_date'],
    ['table' => 'expenses', 'column' => 'expense_date'],
];
$globalMinDate = null;
$globalMaxDate = null;
foreach ($dateRangeSources as $source) {
    $stmt = $pdo->prepare(
        'SELECT MIN(`' . $source['column'] . '`) AS min_d, MAX(`' . $source['column'] . '`) AS max_d'
        . ' FROM `' . $source['table'] . '`'
    );
    $stmt->execute();
    $row = $stmt->fetch();
    if ($row['min_d'] !== null) {
        if ($globalMinDate === null || $row['min_d'] < $globalMinDate) {
            $globalMinDate = $row['min_d'];
        }
        if ($globalMaxDate === null || $row['max_d'] > $globalMaxDate) {
            $globalMaxDate = $row['max_d'];
        }
    }
}

$hasAnyData = $globalMinDate !== null;
$firstMonth = $hasAnyData ? substr($globalMinDate, 0, 7) : null;
$lastMonth = $hasAnyData ? substr($globalMaxDate, 0, 7) : null;

$coconutForecast = ['sufficient' => false, 'months_available' => 0, 'months_required' => FORECAST_MIN_MONTHS_REQUIRED];
$profitForecast = ['sufficient' => false, 'months_available' => 0, 'months_required' => FORECAST_MIN_MONTHS_REQUIRED];
$monthKeys = [];
$coconutSeries = [];
$profitSeries = [];

if ($hasAnyData) {
    // =======================================================
    // ขั้นที่ 2ก: อนุกรม "จำนวนมะพร้าวที่รับ" รายเดือน
    // =======================================================
    $coconutStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(delivery_date, '%Y-%m') AS ym, COALESCE(SUM(coconut_count), 0) AS total
         FROM garden_deliveries GROUP BY ym"
    );
    $coconutStmt->execute();
    $coconutRaw = [];
    foreach ($coconutStmt->fetchAll() as $row) {
        $coconutRaw[$row['ym']] = (float) $row['total'];
    }
    $coconutSeries = buildContinuousMonthlySeries($coconutRaw, $firstMonth, $lastMonth);
    $monthKeys = array_keys($coconutSeries);

    // =======================================================
    // ขั้นที่ 2ข: อนุกรม "กำไรประมาณการ" รายเดือน — สูตรเดียวกับ dashboard.php
    // ทุกรายการ แต่รวม weekly_settlements ทั้ง confirmed และ pending (เขียนใหม่
    // ที่นี่ ไม่แก้/ไม่ย้ายโค้ดจาก dashboard.php)
    // =======================================================
    $huskStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(sale_date, '%Y-%m') AS ym, COALESCE(SUM(truck_count * price_per_truck), 0) AS total
         FROM husk_sales GROUP BY ym"
    );
    $huskStmt->execute();

    $shellStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(sale_date, '%Y-%m') AS ym, COALESCE(SUM(weight_kg * price_per_kg), 0) AS total
         FROM shell_sales GROUP BY ym"
    );
    $shellStmt->execute();

    $wholeCoconutStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(pd.work_date, '%Y-%m') AS ym,
                COALESCE(SUM(wcs.quantity * wcs.price_per_unit), 0) AS total
         FROM whole_coconut_sales wcs
         JOIN production_days pd ON pd.id = wcs.production_day_id
         GROUP BY ym"
    );
    $wholeCoconutStmt->execute();

    $driedMeatSkinStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(sale_date, '%Y-%m') AS ym,
                COALESCE(SUM(
                    COALESCE(dried_meat_kg, 0) * COALESCE(dried_meat_price_per_kg, 0)
                    + COALESCE(skin_kg, 0) * COALESCE(skin_price_per_kg, 0)
                ), 0) AS total
         FROM dried_meat_skin_sales GROUP BY ym"
    );
    $driedMeatSkinStmt->execute();

    // ต่างจาก dashboard.php: ไม่กรอง payment_status — รวมทั้ง confirmed และ pending
    $settlementStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(week_start_date, '%Y-%m') AS ym,
                COALESCE(SUM(COALESCE(water_revenue, 0) + COALESCE(meat_revenue, 0)), 0) AS total
         FROM weekly_settlements GROUP BY ym"
    );
    $settlementStmt->execute();

    $gardenDeliveryCostStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(delivery_date, '%Y-%m') AS ym,
                COALESCE(SUM(
                    COALESCE(tree_count, 0) * tree_labor_rate
                    + COALESCE(coconut_count, 0) * (coconut_price_rate + coconut_carry_rate)
                ), 0) AS total
         FROM garden_deliveries GROUP BY ym"
    );
    $gardenDeliveryCostStmt->execute();

    $peelingCostStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(pd.work_date, '%Y-%m') AS ym,
                COALESCE(SUM(pl.coconuts_peeled * pl.wage_rate_per_coconut), 0) AS total
         FROM peeling_logs pl
         JOIN production_days pd ON pd.id = pl.production_day_id
         GROUP BY ym"
    );
    $peelingCostStmt->execute();

    $expensesStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, COALESCE(SUM(amount), 0) AS total
         FROM expenses GROUP BY ym"
    );
    $expensesStmt->execute();

    $toMap = function (PDOStatement $stmt): array {
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[$row['ym']] = (float) $row['total'];
        }
        return $map;
    };

    $huskRaw = $toMap($huskStmt);
    $shellRaw = $toMap($shellStmt);
    $wholeCoconutRaw = $toMap($wholeCoconutStmt);
    $driedMeatSkinRaw = $toMap($driedMeatSkinStmt);
    $settlementRaw = $toMap($settlementStmt);
    $gardenDeliveryCostRaw = $toMap($gardenDeliveryCostStmt);
    $peelingCostRaw = $toMap($peelingCostStmt);
    $expensesRaw = $toMap($expensesStmt);

    foreach ($monthKeys as $ym) {
        $profitSeries[$ym] =
            ($huskRaw[$ym] ?? 0.0) + ($shellRaw[$ym] ?? 0.0) + ($wholeCoconutRaw[$ym] ?? 0.0)
            + ($driedMeatSkinRaw[$ym] ?? 0.0) + ($settlementRaw[$ym] ?? 0.0)
            - ($gardenDeliveryCostRaw[$ym] ?? 0.0) - ($peelingCostRaw[$ym] ?? 0.0) - ($expensesRaw[$ym] ?? 0.0);
    }

    // =======================================================
    // ขั้นที่ 3-4: backtest เลือกโมเดล + พยากรณ์ 3 เดือนข้างหน้า (แยกต่ออนุกรม)
    // =======================================================
    $coconutForecast = forecastPipeline(
        array_values($coconutSeries),
        $lastMonth,
        FORECAST_BACKTEST_MONTHS,
        FORECAST_MIN_MONTHS_REQUIRED,
        FORECAST_HORIZON_MONTHS
    );
    $profitForecast = forecastPipeline(
        array_values($profitSeries),
        $lastMonth,
        FORECAST_BACKTEST_MONTHS,
        FORECAST_MIN_MONTHS_REQUIRED,
        FORECAST_HORIZON_MONTHS
    );
}

/**
 * buildChartSeries()
 * ต่อค่าจริง $historyMonths เดือนล่าสุดเข้ากับค่าพยากรณ์ 3 เดือน คืน array ของ
 * ['label' => 'm/y', 'value' => float, 'is_forecast' => bool] เรียงตามเวลา
 */
function buildChartSeries(array $monthKeys, array $series, array $pipelineResult, int $historyMonths): array
{
    $items = [];
    $recentMonthKeys = array_slice($monthKeys, -$historyMonths);
    foreach ($recentMonthKeys as $ym) {
        $items[] = [
            'label' => date('m/y', strtotime($ym . '-01')),
            'value' => (float) ($series[$ym] ?? 0.0),
            'is_forecast' => false,
        ];
    }
    if (!empty($pipelineResult['sufficient'])) {
        foreach ($pipelineResult['forecast_months'] as $index => $ym) {
            $items[] = [
                'label' => date('m/y', strtotime($ym . '-01')),
                'value' => (float) $pipelineResult['forecast_values'][$index],
                'is_forecast' => true,
            ];
        }
    }
    return $items;
}

$coconutChartItems = buildChartSeries($monthKeys, $coconutSeries, $coconutForecast, FORECAST_CHART_HISTORY_MONTHS);
$profitChartItems = buildChartSeries($monthKeys, $profitSeries, $profitForecast, FORECAST_CHART_HISTORY_MONTHS);

$coconutChartScalePercents = computeSimpleBarScale(array_column($coconutChartItems, 'value'));
$profitChartScale = computeDivergingBarScale(array_column($profitChartItems, 'value'), FORECAST_CHART_ABOVE_BOX_PX);

// ===========================================================
// ส่วน "เทียบกับเป้าหมาย" — กำไรคาดการณ์ของเดือนถัดไป เทียบกับ monthly_goals
// ===========================================================
$nextMonthKey = null;
$nextMonthProfitForecast = null;
$nextMonthTargetProfit = null;
if (!empty($profitForecast['sufficient'])) {
    $nextMonthKey = $profitForecast['forecast_months'][0];
    $nextMonthProfitForecast = (float) $profitForecast['forecast_values'][0];

    $goalStmt = $pdo->prepare('SELECT target_profit FROM monthly_goals WHERE goal_month = ?');
    $goalStmt->execute([$nextMonthKey]);
    $goalRow = $goalStmt->fetch();
    $nextMonthTargetProfit = $goalRow !== false ? (float) $goalRow['target_profit'] : null;
}

// ===========================================================
// ส่วน "แผน 3 เดือนข้างหน้า" — N (มะพร้าว) มาจาก $coconutForecast และกำไรมาจาก
// $profitForecast ที่คำนวณไว้แล้วด้านบนเท่านั้น (ไม่คำนวณกำไรใหม่ที่นี่) อัตรา
// ผลผลิตต่างๆ เรียกฟังก์ชันล้วนจาก includes/production_model_functions.php
// (safeRatio/leastSquaresRegression/predictLinear) โดย query ข้อมูลเพิ่มด้วย
// รูปแบบเดียวกับ public/production-simulator.php
// ===========================================================
$planMonthsData = [];
if (!empty($coconutForecast['sufficient'])) {
    // --- อัตราต่อลูก (ค่า Z) ของน้ำและเนื้อขาว จากเส้นถดถอยรายสัปดาห์
    //     (query รูปแบบเดียวกับ production-simulator.php ขั้นที่ 1 + 2ก) ---
    $planWeeklyStmt = $pdo->prepare(
        'SELECT ws.week_start_date, ws.week_end_date,
                COALESCE(ws.water_bags, 0) AS water_bags,
                COALESCE(ws.meat_kg, 0) AS meat_kg,
                COALESCE(SUM(cl.coconuts_cracked), 0) AS cracked
         FROM weekly_settlements ws
         LEFT JOIN production_days pd ON pd.work_date BETWEEN ws.week_start_date AND ws.week_end_date
         LEFT JOIN cracking_logs cl ON cl.production_day_id = pd.id
         GROUP BY ws.id, ws.week_start_date, ws.week_end_date, ws.water_bags, ws.meat_kg
         ORDER BY ws.week_start_date'
    );
    $planWeeklyStmt->execute();
    $planCrackedSeries = [];
    $planWaterBagsSeries = [];
    $planMeatKgSeries = [];
    foreach ($planWeeklyStmt->fetchAll() as $row) {
        $cracked = (float) $row['cracked'];
        if ($cracked > 0) {
            $planCrackedSeries[] = $cracked;
            $planWaterBagsSeries[] = (float) $row['water_bags'];
            $planMeatKgSeries[] = (float) $row['meat_kg'];
        }
    }

    $planWaterBagsPerCoconut = 0.0;
    $planMeatKgPerCoconut = 0.0;
    if (!empty($planCrackedSeries)) {
        $planWaterRegression = leastSquaresRegression($planCrackedSeries, $planWaterBagsSeries);
        $planMeatRegression = leastSquaresRegression($planCrackedSeries, $planMeatKgSeries);
        $planMeanCracked = array_sum($planCrackedSeries) / count($planCrackedSeries);
        $planPredictedWaterAtMean = predictLinear($planWaterRegression['a'], $planWaterRegression['b'], $planMeanCracked);
        $planPredictedMeatAtMean = predictLinear($planMeatRegression['a'], $planMeatRegression['b'], $planMeanCracked);
        $planWaterCoconutsPerBag = $planPredictedWaterAtMean > 0 ? safeRatio($planMeanCracked, $planPredictedWaterAtMean) : null;
        $planWaterBagsPerCoconut = $planWaterCoconutsPerBag !== null && $planWaterCoconutsPerBag > 0
            ? 1 / $planWaterCoconutsPerBag : 0.0;
        $planMeatKgPerCoconut = $planPredictedMeatAtMean > 0
            ? (safeRatio($planPredictedMeatAtMean, $planMeanCracked) ?? 0.0) : 0.0;
    }

    // --- อัตราเฉลี่ยจากยอดรวมทั้งช่วงข้อมูล: กะลา/ผิว/เนื้อแห้ง/เปลือก
    //     (query รูปแบบเดียวกับ production-simulator.php ขั้นที่ 2ข) ---
    $planTotalCrackedStmt = $pdo->prepare('SELECT COALESCE(SUM(coconuts_cracked), 0) AS total FROM cracking_logs');
    $planTotalCrackedStmt->execute();
    $planTotalCracked = (float) $planTotalCrackedStmt->fetchColumn();

    $planTotalPeeledStmt = $pdo->prepare('SELECT COALESCE(SUM(coconuts_peeled), 0) AS total FROM peeling_logs');
    $planTotalPeeledStmt->execute();
    $planTotalPeeled = (float) $planTotalPeeledStmt->fetchColumn();

    $planTotalMeatStmt = $pdo->prepare('SELECT COALESCE(SUM(meat_kg), 0) AS total FROM weekly_settlements');
    $planTotalMeatStmt->execute();
    $planTotalMeatKg = (float) $planTotalMeatStmt->fetchColumn();

    $planShellStmt = $pdo->prepare('SELECT COALESCE(SUM(weight_kg), 0) AS total_kg FROM shell_sales');
    $planShellStmt->execute();
    $planShellTotalKg = (float) $planShellStmt->fetchColumn();

    $planHuskStmt = $pdo->prepare('SELECT COALESCE(SUM(truck_count), 0) AS total_trucks FROM husk_sales');
    $planHuskStmt->execute();
    $planHuskTotalTrucks = (float) $planHuskStmt->fetchColumn();

    $planDriedSkinStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(dried_meat_kg), 0) AS total_dried_kg, COALESCE(SUM(skin_kg), 0) AS total_skin_kg
         FROM dried_meat_skin_sales'
    );
    $planDriedSkinStmt->execute();
    $planDriedSkinTotals = $planDriedSkinStmt->fetch();

    $planShellPerCracked = safeRatio($planShellTotalKg, $planTotalCracked) ?? 0.0;
    $planSkinPerMeat = safeRatio((float) $planDriedSkinTotals['total_skin_kg'], $planTotalMeatKg) ?? 0.0;
    $planDriedMeatPerCracked = safeRatio((float) $planDriedSkinTotals['total_dried_kg'], $planTotalCracked) ?? 0.0;
    $planHuskTrucksPerPeeled = safeRatio($planHuskTotalTrucks, $planTotalPeeled) ?? 0.0;

    // --- ต้นต่อวัน: ค่าเฉลี่ยจาก garden_deliveries ทั้งหมด ---
    $planTreeActivityStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(tree_count), 0) AS total_trees, COUNT(DISTINCT delivery_date) AS working_days
         FROM garden_deliveries'
    );
    $planTreeActivityStmt->execute();
    $planTreeActivityTotals = $planTreeActivityStmt->fetch();
    $planAvgTreesPerDay = safeRatio((float) $planTreeActivityTotals['total_trees'], (float) $planTreeActivityTotals['working_days']) ?? 0.0;

    // --- ค่าเฉลี่ยทั้งหมด (fallback เมื่อเดือนเดียวกันในปีก่อนไม่มีข้อมูล) ---
    $planAllWholeStmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) AS total FROM whole_coconut_sales');
    $planAllWholeStmt->execute();
    $planAllWholeTotal = (float) $planAllWholeStmt->fetchColumn();

    $planAllGardenStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(coconut_count), 0) AS total_coconuts, COALESCE(SUM(tree_count), 0) AS total_trees
         FROM garden_deliveries'
    );
    $planAllGardenStmt->execute();
    $planAllGardenTotals = $planAllGardenStmt->fetch();
    $planAllReceivedTotal = (float) $planAllGardenTotals['total_coconuts'];
    $planAllCoconutsPerTree = safeRatio($planAllReceivedTotal, (float) $planAllGardenTotals['total_trees']);

    // --- ต่อเดือนพยากรณ์: สัดส่วนขายทั้งลูก + ลูกต่อต้น (เดือนเดียวกันในปีก่อนๆ) ---
    foreach ($coconutForecast['forecast_months'] as $index => $forecastMonthKey) {
        [$forecastYear, $forecastMonthNumber] = array_map('intval', explode('-', $forecastMonthKey));

        $wholeSameMonthStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(wcs.quantity), 0) AS total_whole
             FROM whole_coconut_sales wcs
             JOIN production_days pd ON pd.id = wcs.production_day_id
             WHERE MONTH(pd.work_date) = ? AND YEAR(pd.work_date) < ?'
        );
        $wholeSameMonthStmt->execute([$forecastMonthNumber, $forecastYear]);
        $sameMonthWhole = (float) $wholeSameMonthStmt->fetchColumn();

        $sameMonthTreeStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(coconut_count), 0) AS total_coconuts, COALESCE(SUM(tree_count), 0) AS total_trees
             FROM garden_deliveries WHERE MONTH(delivery_date) = ? AND YEAR(delivery_date) < ?'
        );
        $sameMonthTreeStmt->execute([$forecastMonthNumber, $forecastYear]);
        $sameMonthTreeTotals = $sameMonthTreeStmt->fetch();
        $sameMonthReceived = (float) $sameMonthTreeTotals['total_coconuts'];

        $wholeSaleRatio = safeRatio($sameMonthWhole, $sameMonthReceived);
        $wholeSaleRatioSource = 'เดือน ' . $forecastMonthNumber . ' ของปีก่อนๆ';
        if ($wholeSaleRatio === null) {
            $wholeSaleRatio = safeRatio($planAllWholeTotal, $planAllReceivedTotal) ?? 0.0;
            $wholeSaleRatioSource = 'ค่าเฉลี่ยทั้งหมด (ไม่มีข้อมูลเดือนนี้ในปีก่อน)';
        }

        if ((float) $sameMonthTreeTotals['total_trees'] > 0) {
            $coconutsPerTree = (float) $sameMonthTreeTotals['total_coconuts'] / (float) $sameMonthTreeTotals['total_trees'];
            $coconutsPerTreeSource = 'เดือน ' . $forecastMonthNumber . ' ของปีก่อนๆ';
        } else {
            $coconutsPerTree = $planAllCoconutsPerTree;
            $coconutsPerTreeSource = 'ค่าเฉลี่ยทั้งหมด (ไม่มีข้อมูลเดือนนี้ในปีก่อน)';
        }

        $receivedN = (float) $coconutForecast['forecast_values'][$index];
        $wholeSoldN = $receivedN * $wholeSaleRatio;
        $processN = $receivedN - $wholeSoldN;

        $waterBagsN = $processN * $planWaterBagsPerCoconut;
        $meatKgN = $processN * $planMeatKgPerCoconut;
        $shellKgN = $processN * $planShellPerCracked;
        $skinKgN = $meatKgN * $planSkinPerMeat;
        $driedMeatKgN = $processN * $planDriedMeatPerCracked;
        $huskTrucksN = $receivedN * $planHuskTrucksPerPeeled;

        $treesNeeded = $coconutsPerTree !== null && $coconutsPerTree > 0 ? $receivedN / $coconutsPerTree : null;
        $climbingDays = $treesNeeded !== null && $planAvgTreesPerDay > 0 ? $treesNeeded / $planAvgTreesPerDay : null;
        $peelingDays = $receivedN / FORECAST_PEELER_CAPACITY_PER_DAY;
        $bagsNeeded = ceil($waterBagsN);
        $packsNeeded = ceil($waterBagsN / FORECAST_WATER_BAG_PACK_SIZE);

        // กำไรคาดการณ์: ใช้ค่าพยากรณ์จากอนุกรมกำไรที่คำนวณไว้แล้วด้านบนเท่านั้น (ไม่คำนวณใหม่)
        $profitValue = !empty($profitForecast['sufficient']) ? (float) $profitForecast['forecast_values'][$index] : null;

        $goalStmtForMonth = $pdo->prepare('SELECT target_profit FROM monthly_goals WHERE goal_month = ?');
        $goalStmtForMonth->execute([$forecastMonthKey]);
        $goalRowForMonth = $goalStmtForMonth->fetch();
        $targetForMonth = $goalRowForMonth !== false ? (float) $goalRowForMonth['target_profit'] : null;

        $planMonthsData[] = [
            'month' => $forecastMonthKey,
            'received' => $receivedN,
            'whole_sold' => $wholeSoldN,
            'process' => $processN,
            'whole_sale_ratio' => $wholeSaleRatio,
            'whole_sale_ratio_source' => $wholeSaleRatioSource,
            'water_bags' => $waterBagsN,
            'meat_kg' => $meatKgN,
            'shell_kg' => $shellKgN,
            'skin_kg' => $skinKgN,
            'dried_meat_kg' => $driedMeatKgN,
            'husk_trucks' => $huskTrucksN,
            'trees_needed' => $treesNeeded,
            'climbing_days' => $climbingDays,
            'peeling_days' => $peelingDays,
            'bags_needed' => $bagsNeeded,
            'packs_needed' => $packsNeeded,
            'coconuts_per_tree' => $coconutsPerTree,
            'coconuts_per_tree_source' => $coconutsPerTreeSource,
            'profit' => $profitValue,
            'target' => $targetForMonth,
        ];
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<?php if (DATA_IS_SIMULATED): ?>
<div class="card">
    <p class="alert alert-warning">ผลในหน้านี้คำนวณจากข้อมูลจำลอง ใช้เพื่อสาธิตวิธีการ ยังไม่ใช่ผลของธุรกิจจริง</p>
</div>
<?php endif; ?>

<div class="dashboard-heading" data-reveal>
    <div>
        <h1 class="section-title">พยากรณ์ล่วงหน้า 3 เดือน</h1>
        <p class="form-hint">ให้ 5 โมเดลแข่งกัน เลือกโมเดลที่คลาดเคลื่อนน้อยที่สุดจากการทดสอบย้อนหลัง 12 เดือน แยกต่ออนุกรม</p>
    </div>
</div>

<?php if (!$hasAnyData): ?>
    <div class="card">
        <p class="goal-seeking-status">ยังไม่มีข้อมูลในระบบให้พยากรณ์</p>
    </div>
<?php else: ?>

    <?php
    $forecastSections = [
        [
            'key' => 'coconut',
            'title' => 'จำนวนมะพร้าวที่รับ',
            'unit' => 'ลูก',
            'result' => $coconutForecast,
            'chart_items' => $coconutChartItems,
            'is_diverging' => false,
            'scale' => $coconutChartScalePercents,
        ],
        [
            'key' => 'profit',
            'title' => 'กำไรประมาณการ',
            'unit' => 'บาท',
            'result' => $profitForecast,
            'chart_items' => $profitChartItems,
            'is_diverging' => true,
            'scale' => $profitChartScale,
        ],
    ];
    $modelLabels = forecastModelLabels();
    $modelDescriptions = forecastModelDescriptions();
    ?>

    <?php foreach ($forecastSections as $section): ?>
        <?php $result = $section['result']; ?>
        <section class="card" data-reveal>
            <h2 class="section-title">พยากรณ์: <?= htmlspecialchars($section['title']) ?></h2>

            <?php if (empty($result['sufficient'])): ?>
                <p class="goal-seeking-status">
                    ข้อมูลยังไม่พอสำหรับพยากรณ์อนุกรมนี้ (มีข้อมูล <?= (int) $result['months_available'] ?> เดือน
                    ต้องการอย่างน้อย <?= (int) $result['months_required'] ?> เดือน)
                </p>
            <?php else: ?>
                <p class="form-hint">
                    โมเดลที่เลือกใช้:
                    <strong><?= htmlspecialchars($modelLabels[$result['best_model']]) ?></strong>
                    (MAE จากการทดสอบย้อนหลัง <?= number_format($result['mae'], 2) ?> <?= htmlspecialchars($section['unit']) ?>)
                </p>

                <div class="goal-seeking-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>เดือน</th>
                                <th>ค่าคาดการณ์</th>
                                <th>ช่วงโดยประมาณ (± MAE)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($result['forecast_months'] as $index => $forecastMonth): ?>
                                <?php
                                $forecastValue = (float) $result['forecast_values'][$index];
                                $rangeLow = $forecastValue - $result['mae'];
                                $rangeHigh = $forecastValue + $result['mae'];
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($forecastMonth) ?></td>
                                    <td class="amount-cell"><?= number_format($forecastValue, 2) ?> <?= htmlspecialchars($section['unit']) ?></td>
                                    <td class="amount-cell"><?= number_format($rangeLow, 2) ?> ถึง <?= number_format($rangeHigh, 2) ?> <?= htmlspecialchars($section['unit']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <h3 class="chart-title">เปรียบเทียบโมเดลทั้งหมด (จากการทดสอบย้อนหลัง)</h3>
                <table>
                    <thead>
                        <tr>
                            <th>โมเดล</th>
                            <th>คำอธิบาย</th>
                            <th>MAE</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (forecastModelKeys() as $modelKey): ?>
                            <?php $isSelected = $modelKey === $result['best_model']; ?>
                            <tr class="<?= $isSelected ? 'row-selected' : '' ?>">
                                <td><?= htmlspecialchars($modelLabels[$modelKey]) ?></td>
                                <td><?= htmlspecialchars($modelDescriptions[$modelKey]) ?></td>
                                <td class="amount-cell">
                                    <?= isset($result['mae_by_model'][$modelKey])
                                        ? number_format($result['mae_by_model'][$modelKey], 2)
                                        : 'ข้อมูลไม่พอทดสอบ' ?>
                                </td>
                                <td><?= $isSelected ? '<span class="supplier-value-badge">เลือกใช้</span>' : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <h3 class="chart-title">ค่าจริง <?= FORECAST_CHART_HISTORY_MONTHS ?> เดือนล่าสุด + ค่าพยากรณ์ <?= FORECAST_HORIZON_MONTHS ?> เดือน</h3>

                <?php
                // แยกรายการเป็น 2 กลุ่ม (ข้อมูลจริง / พยากรณ์) แต่คง index เดิมไว้
                // เพื่ออ้าง $section['scale'][...] ตัวเดียวกับตอนคำนวณสเกลได้ถูกต้อง
                $actualItems = [];
                $forecastItems = [];
                foreach ($section['chart_items'] as $itemIndex => $chartItem) {
                    if ($chartItem['is_forecast']) {
                        $forecastItems[$itemIndex] = $chartItem;
                    } else {
                        $actualItems[$itemIndex] = $chartItem;
                    }
                }
                ?>
                <?php if (!$section['is_diverging']): ?>
                    <div class="forecast-chart-legend">
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--received">รับ (ข้อมูลจริง)</span>
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--received forecast-chart-legend__item--forecast">รับ (พยากรณ์)</span>
                    </div>
                    <div class="forecast-chart">
                        <div class="forecast-chart__group" style="--forecast-chart-weight: <?= count($actualItems) ?>;">
                            <?php foreach ($actualItems as $index => $chartItem): ?>
                                <div class="forecast-chart__column">
                                    <div class="forecast-chart__above">
                                        <span class="forecast-chart__bar forecast-chart__bar--received"
                                              style="height: <?= number_format($section['scale'][$index], 2, '.', '') ?>%"></span>
                                    </div>
                                    <span class="forecast-chart__label"><?= htmlspecialchars($chartItem['label']) ?></span>
                                    <span class="forecast-chart__value"><?= number_format($chartItem['value'], 0) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="forecast-chart__group forecast-chart__group--forecast" style="--forecast-chart-weight: <?= count($forecastItems) ?>;">
                            <span class="forecast-chart__group-label">พยากรณ์</span>
                            <?php foreach ($forecastItems as $index => $chartItem): ?>
                                <div class="forecast-chart__column">
                                    <div class="forecast-chart__above">
                                        <span class="forecast-chart__bar forecast-chart__bar--received forecast-chart__bar--forecast"
                                              style="height: <?= number_format($section['scale'][$index], 2, '.', '') ?>%"></span>
                                    </div>
                                    <span class="forecast-chart__label"><?= htmlspecialchars($chartItem['label']) ?></span>
                                    <span class="forecast-chart__value"><?= number_format($chartItem['value'], 0) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="forecast-chart-legend">
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--profit">กำไร (ข้อมูลจริง)</span>
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--loss">ขาดทุน (ข้อมูลจริง)</span>
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--profit forecast-chart-legend__item--forecast">กำไร (พยากรณ์)</span>
                        <span class="forecast-chart-legend__item forecast-chart-legend__item--loss forecast-chart-legend__item--forecast">ขาดทุน (พยากรณ์)</span>
                    </div>
                    <div class="forecast-chart">
                        <div class="forecast-chart__group" style="--forecast-chart-weight: <?= count($actualItems) ?>;">
                            <?php foreach ($actualItems as $index => $chartItem): ?>
                                <?php
                                $scaleItem = $section['scale']['percents'][$index];
                                $isPositive = $scaleItem['zone'] === 'above';
                                $barColorClass = $isPositive ? 'forecast-chart__bar--profit' : 'forecast-chart__bar--loss';
                                ?>
                                <div class="forecast-chart__column">
                                    <div class="forecast-chart__above">
                                        <?php if ($isPositive): ?>
                                            <span class="forecast-chart__bar <?= $barColorClass ?>"
                                                  style="height: <?= number_format($scaleItem['percent'], 2, '.', '') ?>%"></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="forecast-chart__baseline"></div>
                                    <div class="forecast-chart__below" style="height: <?= number_format($section['scale']['below_box_px'], 2, '.', '') ?>px">
                                        <?php if (!$isPositive): ?>
                                            <span class="forecast-chart__bar <?= $barColorClass ?>"
                                                  style="height: <?= number_format($scaleItem['percent'], 2, '.', '') ?>%"></span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="forecast-chart__label"><?= htmlspecialchars($chartItem['label']) ?></span>
                                    <span class="forecast-chart__value"><?= number_format($chartItem['value'], 0) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="forecast-chart__group forecast-chart__group--forecast" style="--forecast-chart-weight: <?= count($forecastItems) ?>;">
                            <span class="forecast-chart__group-label">พยากรณ์</span>
                            <?php foreach ($forecastItems as $index => $chartItem): ?>
                                <?php
                                $scaleItem = $section['scale']['percents'][$index];
                                $isPositive = $scaleItem['zone'] === 'above';
                                $barColorClass = $isPositive ? 'forecast-chart__bar--profit' : 'forecast-chart__bar--loss';
                                ?>
                                <div class="forecast-chart__column">
                                    <div class="forecast-chart__above">
                                        <?php if ($isPositive): ?>
                                            <span class="forecast-chart__bar <?= $barColorClass ?> forecast-chart__bar--forecast"
                                                  style="height: <?= number_format($scaleItem['percent'], 2, '.', '') ?>%"></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="forecast-chart__baseline"></div>
                                    <div class="forecast-chart__below" style="height: <?= number_format($section['scale']['below_box_px'], 2, '.', '') ?>px">
                                        <?php if (!$isPositive): ?>
                                            <span class="forecast-chart__bar <?= $barColorClass ?> forecast-chart__bar--forecast"
                                                  style="height: <?= number_format($scaleItem['percent'], 2, '.', '') ?>%"></span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="forecast-chart__label"><?= htmlspecialchars($chartItem['label']) ?></span>
                                    <span class="forecast-chart__value"><?= number_format($chartItem['value'], 0) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <section class="card" data-reveal>
        <h2 class="section-title">แผน 3 เดือนข้างหน้า</h2>
        <?php if (empty($planMonthsData)): ?>
            <p class="goal-seeking-status">ข้อมูลยังไม่พอสำหรับวางแผน (ต้องมีค่าพยากรณ์มะพร้าวที่รับก่อน)</p>
        <?php else: ?>
            <?php $planColumnCount = count($planMonthsData) + 1; ?>
            <div class="goal-seeking-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>รายการ</th>
                            <?php foreach ($planMonthsData as $monthData): ?>
                                <th><?= htmlspecialchars($monthData['month']) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-total"><th colspan="<?= $planColumnCount ?>">มะพร้าว</th></tr>
                        <tr>
                            <th>คาดว่าจะรับ (ลูก)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['received'], 0) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>ขายทั้งลูก (ลูก)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['whole_sold'], 0) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>แปรรูป (ลูก)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['process'], 0) ?></td>
                            <?php endforeach; ?>
                        </tr>

                        <tr class="table-total"><th colspan="<?= $planColumnCount ?>">สิ่งที่จะได้</th></tr>
                        <tr>
                            <th>ถุงน้ำ</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['water_bags'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>เนื้อขาว (กก.)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['meat_kg'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>กะลา (กก.)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['shell_kg'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>ผิว (กก.)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['skin_kg'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>เนื้อแห้ง (กก.)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['dried_meat_kg'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>เปลือก (คัน)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['husk_trucks'], 2) ?></td>
                            <?php endforeach; ?>
                        </tr>

                        <tr class="table-total"><th colspan="<?= $planColumnCount ?>">สิ่งที่ต้องใช้</th></tr>
                        <tr>
                            <th>ต้นที่ต้องขึ้น</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell">
                                    <?= $m['trees_needed'] !== null ? number_format($m['trees_needed'], 0) : 'คำนวณไม่ได้' ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>วันขึ้นมะพร้าว</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell">
                                    <?= $m['climbing_days'] !== null ? number_format($m['climbing_days'], 1) : 'คำนวณไม่ได้' ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>วันปลอก</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['peeling_days'], 1) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>ถุงน้ำ (ใบ / แพ็ค)</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= number_format($m['bags_needed'], 0) ?> / <?= number_format($m['packs_needed'], 0) ?></td>
                            <?php endforeach; ?>
                        </tr>

                        <tr class="table-total"><th colspan="<?= $planColumnCount ?>">เทียบเป้าหมาย</th></tr>
                        <tr>
                            <th>กำไรคาดการณ์</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= $m['profit'] !== null ? number_format($m['profit'], 2) . ' บาท' : '-' ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>เป้ากำไร</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell"><?= $m['target'] !== null ? number_format($m['target'], 2) . ' บาท' : 'ยังไม่ตั้ง' ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>ส่วนต่าง</th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td class="amount-cell">
                                    <?= ($m['profit'] !== null && $m['target'] !== null)
                                        ? number_format($m['profit'] - $m['target'], 2) . ' บาท'
                                        : '-' ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th></th>
                            <?php foreach ($planMonthsData as $m): ?>
                                <td>
                                    <?php if ($m['target'] !== null): ?>
                                        <a href="production-simulator.php?plan_month=<?= urlencode($m['month']) ?>&plan_target=<?= urlencode(number_format($m['target'], 2, '.', '')) ?>#plan">วางแผนจากเป้านี้</a>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="goal-seeking-note">ตัวเลขทั้งหมดเป็นค่าประมาณจากค่าพยากรณ์และอัตราที่ระบบเรียนรู้จากข้อมูลย้อนหลัง</p>
        <?php endif; ?>
    </section>

    <section class="card" data-reveal>
        <h2 class="section-title">เทียบกับเป้าหมาย</h2>
        <?php if (empty($profitForecast['sufficient'])): ?>
            <p class="goal-seeking-status">ยังไม่มีค่าพยากรณ์กำไร (ข้อมูลไม่พอ) จึงยังเทียบกับเป้าหมายไม่ได้</p>
        <?php else: ?>
            <p class="form-hint">กำไรคาดการณ์เดือน <?= htmlspecialchars($nextMonthKey) ?> (เดือนถัดไป)</p>
            <div class="goal-summary">
                <div>
                    <span class="goal-summary__label">กำไรคาดการณ์</span>
                    <strong><?= number_format($nextMonthProfitForecast, 2) ?> บาท</strong>
                </div>
                <div>
                    <span class="goal-summary__label">เป้าหมายเดือนนี้</span>
                    <strong>
                        <?= $nextMonthTargetProfit !== null
                            ? number_format($nextMonthTargetProfit, 2) . ' บาท'
                            : 'ยังไม่ได้ตั้งเป้าหมายเดือนนี้' ?>
                    </strong>
                </div>
                <?php if ($nextMonthTargetProfit !== null): ?>
                    <div class="goal-summary__percent">
                        <span class="goal-summary__label">ส่วนต่าง</span>
                        <strong><?= number_format($nextMonthProfitForecast - $nextMonthTargetProfit, 2) ?> บาท</strong>
                    </div>
                <?php endif; ?>
            </div>
            <p class="form-hint">
                <a href="dashboard.php?month=<?= urlencode($nextMonthKey) ?>">
                    <?= $nextMonthTargetProfit !== null ? 'ไปตั้ง/ปรับเป้าหมายเดือนนี้' : 'ยังไม่ได้ตั้งเป้าหมายเดือนนี้ — ไปตั้งเป้าหมาย' ?>
                </a>
            </p>
        <?php endif; ?>
    </section>

    <section class="card" data-reveal>
        <h2 class="section-title">วิธีคิดและข้อจำกัด</h2>
        <p class="goal-seeking-note">
            ระบบทดสอบย้อนหลังแบบ rolling ทีละเดือน: สำหรับแต่ละเดือนใน <?= FORECAST_BACKTEST_MONTHS ?> เดือนล่าสุด
            จะใช้เฉพาะข้อมูลก่อนเดือนนั้นมาพยากรณ์เดือนนั้นด้วยแต่ละโมเดล แล้วเทียบกับค่าจริงเพื่อหาค่าคลาดเคลื่อน
            เฉลี่ย (MAE) ของแต่ละโมเดล จากนั้นเลือกโมเดลที่ MAE ต่ำสุดมาใช้พยากรณ์ <?= FORECAST_HORIZON_MONTHS ?> เดือนข้างหน้าจริง
            (โมเดลที่ชนะของแต่ละอนุกรมอาจไม่เหมือนกัน)
        </p>
        <p class="goal-seeking-note">
            ช่วงข้อมูลที่ใช้: <?= htmlspecialchars($firstMonth) ?> ถึง <?= htmlspecialchars($lastMonth) ?>
            (มะพร้าวที่รับ <?= (int) ($coconutForecast['months_available'] ?? 0) ?> เดือน,
            กำไรประมาณการ <?= (int) ($profitForecast['months_available'] ?? 0) ?> เดือน)
        </p>
        <p class="goal-seeking-note">
            ค่าพยากรณ์ทั้งหมดเป็นค่าประมาณจากแนวโน้มในอดีตเท่านั้น ไม่ใช่การรับประกันผลที่จะเกิดขึ้นจริง
            (เช่น การเปลี่ยนฤดู ราคาตลาด หรือเหตุการณ์ที่ไม่เคยเกิดในข้อมูลย้อนหลัง อาจทำให้ค่าจริงต่างจากค่าพยากรณ์มาก)
        </p>
    </section>

<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
