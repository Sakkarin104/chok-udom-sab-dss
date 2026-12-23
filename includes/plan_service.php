<?php
/**
 * includes/plan_service.php
 * ----------------------------------------------------------
 * ฟังก์ชันกลางสำหรับคำนวณ "แผนจากเป้ากำไร" — ย้ายมาจากโค้ดเดิมในส่วนโหมด
 * "อยากได้กำไรเดือนละเท่าไร" ของ public/production-simulator.php เพื่อให้
 * production-simulator.php และ public/dashboard.php เรียกใช้จุดเดียวกัน
 * ไม่มีสองที่คำนวณชุดเดียวกันแยกกัน (กันปัญหาตัวเลขขัดกันระหว่างสองหน้า)
 *
 * ดึงข้อมูลด้วย PDO prepared statement เอง แล้วเรียกฟังก์ชันล้วนใน
 * includes/production_model_functions.php — ไม่มี HTML ในไฟล์นี้
 * ----------------------------------------------------------
 */

require_once __DIR__ . '/production_model_functions.php';

// ค่าเหล่านี้ต้องตรงกับ SIM_MIN_WEEKS_REQUIRED/PEELER_CAPACITY_PER_DAY/ฯลฯ
// ใน public/production-simulator.php (ไฟล์นั้นใช้ชุดข้อมูล/อัตราเดียวกันนี้
// สำหรับโหมด "สัปดาห์นี้จะได้เท่าไร" และ "ระบบคิดอย่างไร" ด้วย)
const PLAN_SERVICE_MIN_WEEKS_REQUIRED = 8;
const PLAN_SERVICE_COST_WINDOW_WEEKS = 8;
const PLAN_SERVICE_WATER_BAG_PACK_SIZE = 135;
const PLAN_SERVICE_DEFAULT_TARGET_PROFIT = 20000.0;
const PLAN_SERVICE_DEFAULT_WEEKS = 4;
const PLAN_SERVICE_DEFAULT_WHOLE_ORDER_PER_WEEK = 1200.0;

/**
 * buildGoalPlan()
 * คำนวณแผนจากเป้ากำไรสำหรับเดือนเดียว ผลลัพธ์ชุดเดียวกับที่โหมด
 * "อยากได้กำไรเดือนละเท่าไร" ของ production-simulator.php ใช้แสดงผลทั้งหมด
 * (กล่องสรุป, การ์ดตัวเลข, ตาราง ก-จ)
 *
 * $planMonth: รูปแบบ 'YYYY-MM' หรือ null = ใช้ค่าเริ่มต้น (เดือนถัดจากเดือน
 *             สุดท้ายที่มีข้อมูล) — ผู้เรียกต้องตรวจรูปแบบให้ถูกต้องเองก่อนส่งมา
 * $planTarget: null = ใช้เป้าที่ตั้งไว้ใน monthly_goals ของเดือนนั้น ถ้าไม่มี
 *              ใช้ PLAN_SERVICE_DEFAULT_TARGET_PROFIT
 * $overrides: ['weeks', 'whole_order_per_week', 'whole_price', 'water_price',
 *              'meat_price'] — คีย์ที่ไม่ได้ส่งมาใช้ค่าเริ่มต้นเดียวกับฟอร์มเดิม
 *              (weeks=4, whole_order_per_week=1200, whole_price=8, water/meat
 *              price = ใบเสนอราคาล่าสุดใน weekly_price_quotes)
 *
 * คืนค่า ['has_sufficient_data', 'week_count', 'min_weeks_required',
 *   'plan_month', 'plan_target', 'plan_weeks', 'plan_whole_order_per_week',
 *   'plan_whole_price', 'plan_water_price', 'plan_meat_price',
 *   'result' (จาก planMonthlyProduction() หรือ null ถ้าข้อมูลไม่พอ),
 *   'alternatives' (จาก planAlternativesAtFixedN() หรือ null),
 *   'coconuts_per_tree_rate', 'coconuts_per_tree_source', 'avg_trees_per_day',
 *   'avg_weekly_received']
 */
function buildGoalPlan(PDO $pdo, ?string $planMonth = null, ?float $planTarget = null, array $overrides = []): array
{
    // =======================================================
    // ขั้นที่ 1: อนุกรมรายสัปดาห์ (จำนวนที่เฉาะ, water_bags, meat_kg)
    // =======================================================
    $weeklyStmt = $pdo->prepare(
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
    $weeklyStmt->execute();

    $weeklySeries = [];
    foreach ($weeklyStmt->fetchAll() as $row) {
        $cracked = (float) $row['cracked'];
        if ($cracked > 0) {
            $weeklySeries[] = [
                'week_start_date' => $row['week_start_date'],
                'week_end_date' => $row['week_end_date'],
                'cracked' => $cracked,
                'water_bags' => (float) $row['water_bags'],
                'meat_kg' => (float) $row['meat_kg'],
            ];
        }
    }
    $weekCount = count($weeklySeries);
    $hasSufficientData = $weekCount >= PLAN_SERVICE_MIN_WEEKS_REQUIRED;

    if (!$hasSufficientData) {
        return [
            'has_sufficient_data' => false,
            'week_count' => $weekCount,
            'min_weeks_required' => PLAN_SERVICE_MIN_WEEKS_REQUIRED,
            'plan_month' => $planMonth,
            'plan_target' => $planTarget,
            'plan_weeks' => null,
            'plan_whole_order_per_week' => null,
            'plan_whole_price' => null,
            'plan_water_price' => null,
            'plan_meat_price' => null,
            'result' => null,
            'alternatives' => null,
            'coconuts_per_tree_rate' => 0.0,
            'coconuts_per_tree_source' => '',
            'avg_trees_per_day' => 0.0,
            'avg_weekly_received' => 0.0,
        ];
    }

    // =======================================================
    // ขั้นที่ 2ก: linear regression (least squares) 2 สมการ
    // =======================================================
    $crackedSeries = array_column($weeklySeries, 'cracked');
    $waterBagsSeries = array_column($weeklySeries, 'water_bags');
    $meatKgSeries = array_column($weeklySeries, 'meat_kg');

    $waterRegression = leastSquaresRegression($crackedSeries, $waterBagsSeries);
    $meatRegression = leastSquaresRegression($crackedSeries, $meatKgSeries);

    // ค่าเฉลี่ยของ x (จำนวนที่เฉาะ/สัปดาห์) ของข้อมูลที่ใช้ฝึก — ใช้แปลสมการเป็น
    // อัตราเฉลี่ยต่อลูก (ค่า Z) ที่จุดเฉลี่ย (ถูกต้องกว่าการใช้ 1/b หรือ b ตรงๆ
    // เมื่อ intercept ไม่ใช่ 0) — เหมือนที่ production-simulator.php ใช้
    $meanCrackedPerWeek = array_sum($crackedSeries) / count($crackedSeries);
    $predictedWaterAtMean = predictLinear($waterRegression['a'], $waterRegression['b'], $meanCrackedPerWeek);
    $predictedMeatAtMean = predictLinear($meatRegression['a'], $meatRegression['b'], $meanCrackedPerWeek);
    $waterCoconutsPerBagAtMean = $predictedWaterAtMean > 0 ? safeRatio($meanCrackedPerWeek, $predictedWaterAtMean) : null;
    $meatKgPerCoconutAtMean = $predictedMeatAtMean > 0 ? safeRatio($predictedMeatAtMean, $meanCrackedPerWeek) : null;

    // =======================================================
    // ขั้นที่ 2ข: อัตราเฉลี่ยจากยอดรวมทั้งช่วงข้อมูล (ขายเป็นก้อน ไม่ใช่ทุกสัปดาห์)
    // =======================================================
    $totalCrackedStmt = $pdo->prepare('SELECT COALESCE(SUM(coconuts_cracked), 0) AS total FROM cracking_logs');
    $totalCrackedStmt->execute();
    $totalCracked = (float) $totalCrackedStmt->fetchColumn();

    $totalPeeledStmt = $pdo->prepare('SELECT COALESCE(SUM(coconuts_peeled), 0) AS total FROM peeling_logs');
    $totalPeeledStmt->execute();
    $totalPeeled = (float) $totalPeeledStmt->fetchColumn();

    $totalMeatStmt = $pdo->prepare('SELECT COALESCE(SUM(meat_kg), 0) AS total FROM weekly_settlements');
    $totalMeatStmt->execute();
    $totalMeatKg = (float) $totalMeatStmt->fetchColumn();

    $shellStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(weight_kg), 0) AS total_kg,
                COALESCE(SUM(weight_kg * price_per_kg), 0) AS total_revenue
         FROM shell_sales'
    );
    $shellStmt->execute();
    $shellTotals = $shellStmt->fetch();

    $huskStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(truck_count), 0) AS total_trucks,
                COALESCE(SUM(truck_count * price_per_truck), 0) AS total_revenue
         FROM husk_sales'
    );
    $huskStmt->execute();
    $huskTotals = $huskStmt->fetch();

    $driedMeatSkinStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(dried_meat_kg), 0) AS total_dried_kg,
                COALESCE(SUM(dried_meat_kg * dried_meat_price_per_kg), 0) AS total_dried_revenue,
                COALESCE(SUM(skin_kg), 0) AS total_skin_kg,
                COALESCE(SUM(skin_kg * skin_price_per_kg), 0) AS total_skin_revenue
         FROM dried_meat_skin_sales'
    );
    $driedMeatSkinStmt->execute();
    $driedMeatSkinTotals = $driedMeatSkinStmt->fetch();

    $avgRates = [
        'shell_per_cracked' => safeRatio((float) $shellTotals['total_kg'], $totalCracked) ?? 0.0,
        'skin_per_meat' => safeRatio((float) $driedMeatSkinTotals['total_skin_kg'], $totalMeatKg) ?? 0.0,
        'dried_meat_per_cracked' => safeRatio((float) $driedMeatSkinTotals['total_dried_kg'], $totalCracked) ?? 0.0,
        'husk_trucks_per_peeled' => safeRatio((float) $huskTotals['total_trucks'], $totalPeeled) ?? 0.0,
    ];
    $avgPrices = [
        'shell' => safeRatio((float) $shellTotals['total_revenue'], (float) $shellTotals['total_kg']) ?? 0.0,
        'husk' => safeRatio((float) $huskTotals['total_revenue'], (float) $huskTotals['total_trucks']) ?? 0.0,
        'dried_meat' => safeRatio((float) $driedMeatSkinTotals['total_dried_revenue'], (float) $driedMeatSkinTotals['total_dried_kg']) ?? 0.0,
        'skin' => safeRatio((float) $driedMeatSkinTotals['total_skin_revenue'], (float) $driedMeatSkinTotals['total_skin_kg']) ?? 0.0,
    ];

    // =======================================================
    // ขั้นที่ 2ค: ต้นทุนจาก 8 สัปดาห์ทำงานล่าสุด
    // =======================================================
    $last8Weeks = array_slice($weeklySeries, -PLAN_SERVICE_COST_WINDOW_WEEKS);
    $costWindowStart = $last8Weeks[0]['week_start_date'];
    $costWindowEnd = end($last8Weeks)['week_end_date'];
    $costWindowWeekCount = count($last8Weeks);

    $gardenCostStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(
             COALESCE(tree_count, 0) * tree_labor_rate
             + COALESCE(coconut_count, 0) * (coconut_price_rate + coconut_carry_rate)
         ), 0) AS total_cost,
         COALESCE(SUM(coconut_count), 0) AS total_coconuts
         FROM garden_deliveries WHERE delivery_date BETWEEN ? AND ?'
    );
    $gardenCostStmt->execute([$costWindowStart, $costWindowEnd]);
    $gardenCostTotals = $gardenCostStmt->fetch();

    $peelingCostStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(pl.coconuts_peeled * pl.wage_rate_per_coconut), 0) AS total_cost,
                COALESCE(SUM(pl.coconuts_peeled), 0) AS total_peeled
         FROM peeling_logs pl
         JOIN production_days pd ON pd.id = pl.production_day_id
         WHERE pd.work_date BETWEEN ? AND ?'
    );
    $peelingCostStmt->execute([$costWindowStart, $costWindowEnd]);
    $peelingCostTotals = $peelingCostStmt->fetch();

    $iceFuelStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) AS total
         FROM expenses WHERE category IN ('ice', 'fuel') AND expense_date BETWEEN ? AND ?"
    );
    $iceFuelStmt->execute([$costWindowStart, $costWindowEnd]);
    $iceFuelTotal = (float) $iceFuelStmt->fetchColumn();

    $latestBagStmt = $pdo->prepare(
        "SELECT amount FROM expenses WHERE category = 'bag' ORDER BY expense_date DESC LIMIT 1"
    );
    $latestBagStmt->execute();
    $latestBagRow = $latestBagStmt->fetch();
    $bagPackAmount = $latestBagRow !== false ? (float) $latestBagRow['amount'] : null;

    $learnedCosts = [
        'coconut_per_unit' => safeRatio((float) $gardenCostTotals['total_cost'], (float) $gardenCostTotals['total_coconuts']) ?? 0.0,
        'peeling_per_unit' => safeRatio((float) $peelingCostTotals['total_cost'], (float) $peelingCostTotals['total_peeled']) ?? 0.0,
        'bag_per_unit' => $bagPackAmount !== null ? $bagPackAmount / PLAN_SERVICE_WATER_BAG_PACK_SIZE : 0.0,
        'ice_fuel_per_week' => $costWindowWeekCount > 0 ? $iceFuelTotal / $costWindowWeekCount : 0.0,
    ];

    $latestQuoteStmt = $pdo->prepare(
        'SELECT water_price_per_bag, meat_price_per_kg FROM weekly_price_quotes ORDER BY week_start_date DESC LIMIT 1'
    );
    $latestQuoteStmt->execute();
    $latestQuoteRow = $latestQuoteStmt->fetch();
    $defaultWaterPrice = $latestQuoteRow !== false && $latestQuoteRow['water_price_per_bag'] !== null
        ? (float) $latestQuoteRow['water_price_per_bag'] : 0.0;
    $defaultMeatPrice = $latestQuoteRow !== false && $latestQuoteRow['meat_price_per_kg'] !== null
        ? (float) $latestQuoteRow['meat_price_per_kg'] : 0.0;

    // =======================================================
    // ข้อมูลเพิ่มสำหรับแผน: มะพร้าวที่รับเฉลี่ย/สัปดาห์ ต้นเฉลี่ย/วัน
    // =======================================================
    $qualifyingWeekStarts = array_column($weeklySeries, 'week_start_date');
    $weeklyReceivedStmt = $pdo->prepare(
        'SELECT ws.week_start_date, COALESCE(SUM(gd.coconut_count), 0) AS received
         FROM weekly_settlements ws
         LEFT JOIN garden_deliveries gd ON gd.delivery_date BETWEEN ws.week_start_date AND ws.week_end_date
         GROUP BY ws.id, ws.week_start_date
         ORDER BY ws.week_start_date'
    );
    $weeklyReceivedStmt->execute();
    $qualifyingWeekStartSet = array_flip($qualifyingWeekStarts);
    $weeklyReceivedSeries = [];
    foreach ($weeklyReceivedStmt->fetchAll() as $row) {
        if (isset($qualifyingWeekStartSet[$row['week_start_date']])) {
            $weeklyReceivedSeries[] = (float) $row['received'];
        }
    }
    $avgWeeklyReceived = !empty($weeklyReceivedSeries) ? array_sum($weeklyReceivedSeries) / count($weeklyReceivedSeries) : 0.0;

    $gardenActivityStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(tree_count), 0) AS total_trees,
                COUNT(DISTINCT delivery_date) AS working_days
         FROM garden_deliveries WHERE delivery_date BETWEEN ? AND ?'
    );
    $gardenActivityStmt->execute([$costWindowStart, $costWindowEnd]);
    $gardenActivityTotals = $gardenActivityStmt->fetch();
    $avgTreesPerDay = safeRatio((float) $gardenActivityTotals['total_trees'], (float) $gardenActivityTotals['working_days']) ?? 0.0;

    // เดือนเป้าหมายเริ่มต้น = เดือนถัดจากเดือนสุดท้ายที่มีข้อมูล (ถ้าไม่ได้ระบุมา)
    if ($planMonth === null) {
        $lastDataMonth = substr(end($weeklySeries)['week_end_date'], 0, 7);
        $planMonth = date('Y-m', strtotime($lastDataMonth . '-01 +1 month'));
    }

    if ($planTarget === null) {
        $planGoalStmt = $pdo->prepare('SELECT target_profit FROM monthly_goals WHERE goal_month = ?');
        $planGoalStmt->execute([$planMonth]);
        $planGoalRow = $planGoalStmt->fetch();
        $planTarget = $planGoalRow !== false ? (float) $planGoalRow['target_profit'] : PLAN_SERVICE_DEFAULT_TARGET_PROFIT;
    }

    $planWeeks = $overrides['weeks'] ?? PLAN_SERVICE_DEFAULT_WEEKS;
    $planWholeOrderPerWeek = $overrides['whole_order_per_week'] ?? PLAN_SERVICE_DEFAULT_WHOLE_ORDER_PER_WEEK;
    $planWholePrice = $overrides['whole_price'] ?? 8.0;
    $planWaterPrice = $overrides['water_price'] ?? $defaultWaterPrice;
    $planMeatPrice = $overrides['meat_price'] ?? $defaultMeatPrice;

    // ลูกต่อต้น: เรียนรู้จาก garden_deliveries เดือนเดียวกันในปีก่อนๆ ของเดือนเป้าหมาย
    // ถ้าไม่มีข้อมูล ใช้ค่าเฉลี่ยทั้งหมดแทน
    [$planYear, $planMonthNumber] = array_map('intval', explode('-', $planMonth));
    $sameMonthStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(coconut_count), 0) AS total_coconuts, COALESCE(SUM(tree_count), 0) AS total_trees
         FROM garden_deliveries WHERE MONTH(delivery_date) = ? AND YEAR(delivery_date) < ?'
    );
    $sameMonthStmt->execute([$planMonthNumber, $planYear]);
    $sameMonthTotals = $sameMonthStmt->fetch();

    if ((float) $sameMonthTotals['total_trees'] > 0) {
        $coconutsPerTreeRate = (float) $sameMonthTotals['total_coconuts'] / (float) $sameMonthTotals['total_trees'];
        $coconutsPerTreeSource = 'เดือน ' . $planMonthNumber . ' ของปีก่อนๆ (ไม่รวมปี ' . $planYear . ')';
    } else {
        $overallTreeStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(coconut_count), 0) AS total_coconuts, COALESCE(SUM(tree_count), 0) AS total_trees
             FROM garden_deliveries'
        );
        $overallTreeStmt->execute();
        $overallTreeTotals = $overallTreeStmt->fetch();
        $coconutsPerTreeRate = safeRatio((float) $overallTreeTotals['total_coconuts'], (float) $overallTreeTotals['total_trees']) ?? 0.0;
        $coconutsPerTreeSource = 'ค่าเฉลี่ยทั้งหมด (ไม่มีข้อมูลเดือนนี้ในปีก่อน)';
    }

    $planRates = [
        'water_bags_per_coconut' => $waterCoconutsPerBagAtMean !== null && $waterCoconutsPerBagAtMean > 0
            ? 1 / $waterCoconutsPerBagAtMean : 0.0,
        'meat_kg_per_coconut' => $meatKgPerCoconutAtMean ?? 0.0,
        'shell_per_cracked' => $avgRates['shell_per_cracked'],
        'skin_per_meat' => $avgRates['skin_per_meat'],
        'dried_meat_per_cracked' => $avgRates['dried_meat_per_cracked'],
        'husk_trucks_per_peeled' => $avgRates['husk_trucks_per_peeled'],
    ];

    $planResult = planMonthlyProduction(
        $planTarget,
        $planWeeks,
        $planWholeOrderPerWeek,
        ['whole' => $planWholePrice, 'water' => $planWaterPrice, 'meat' => $planMeatPrice],
        $planRates,
        $avgPrices,
        $learnedCosts
    );

    $planAlternatives = planAlternativesAtFixedN(
        $planTarget,
        $avgWeeklyReceived * $planWeeks,
        $planWeeks,
        $planWholeOrderPerWeek,
        ['whole' => $planWholePrice, 'water' => $planWaterPrice, 'meat' => $planMeatPrice],
        $planRates,
        $avgPrices,
        $learnedCosts
    );

    return [
        'has_sufficient_data' => true,
        'week_count' => $weekCount,
        'min_weeks_required' => PLAN_SERVICE_MIN_WEEKS_REQUIRED,
        'plan_month' => $planMonth,
        'plan_target' => $planTarget,
        'plan_weeks' => $planWeeks,
        'plan_whole_order_per_week' => $planWholeOrderPerWeek,
        'plan_whole_price' => $planWholePrice,
        'plan_water_price' => $planWaterPrice,
        'plan_meat_price' => $planMeatPrice,
        'result' => $planResult,
        'alternatives' => $planAlternatives,
        'coconuts_per_tree_rate' => $coconutsPerTreeRate,
        'coconuts_per_tree_source' => $coconutsPerTreeSource,
        'avg_trees_per_day' => $avgTreesPerDay,
        'avg_weekly_received' => $avgWeeklyReceived,
    ];
}
