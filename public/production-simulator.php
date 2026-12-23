<?php
/**
 * public/production-simulator.php
 * ----------------------------------------------------------
 * จำลองการผลิตและการขาย — เรียนรู้อัตราผลผลิต/ต้นทุนจากข้อมูลย้อนหลัง แล้วให้
 * ผู้ใช้ลองสถานการณ์ของสัปดาห์ (มะพร้าวที่จะรับ/ราคาต่างๆ) พร้อมเทียบว่าขาย
 * ทั้งลูกหรือแปรรูปได้กำไรมากกว่ากัน
 *
 * สัปดาห์ = week_start_date/week_end_date ของ weekly_settlements (วันอาทิตย์
 * ถึงวันเสาร์) ใช้เฉพาะสัปดาห์ที่มีทั้งจำนวนเฉาะ > 0 และมีแถว weekly_settlements
 * ----------------------------------------------------------
 */

// ข้อมูลในระบบนี้เป็นข้อมูลจำลอง (seed_simulation.php) — ไม่ใช่ยอดธุรกิจจริง
const DATA_IS_SIMULATED = true;

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/production_model_functions.php';
require_once __DIR__ . '/../includes/plan_service.php';

$pageTitle = 'วางแผนจากเป้าหมาย';

// ค่าคงที่ของหน้านี้
const SIM_MIN_WEEKS_REQUIRED = 8;
const SIM_COST_WINDOW_WEEKS = 8;
const SIM_WATER_BAG_PACK_SIZE = 135; // ใบ/แพ็ค (ค่าจากเจ้าของธุรกิจ)

// ค่าคงที่ของส่วน "วางแผนจากเป้ากำไร"
const PEELER_CAPACITY_PER_DAY = 500; // ลูก/วัน/คนปลอก (ค่าจากเจ้าของธุรกิจ)
const PLAN_WORK_DAYS_PER_WEEK = 5;   // วันรับ/ปลอกต่อสัปดาห์ (อาทิตย์-พฤหัส)
const PLAN_DEFAULT_TARGET_PROFIT = 20000.0;
const PLAN_DEFAULT_WEEKS = 4;
const PLAN_WEEKS_MIN = 1;
const PLAN_WEEKS_MAX = 5;
const PLAN_DEFAULT_WHOLE_ORDER_PER_WEEK = 1200.0;
const PLAN_NEAR_AVERAGE_FACTOR = 1.1; // ไม่เกินค่าเฉลี่ย x 1.1 ถือว่า "ใกล้เคียงที่ทำอยู่"

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="card"><p class="alert alert-error">เชื่อมต่อฐานข้อมูลไม่สำเร็จ: '
        . htmlspecialchars($e->getMessage()) . '</p></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

/** ตรวจค่าตัวเลขไม่ติดลบจาก query string — คืน float หรือ null ถ้าไม่ผ่าน */
function readNonNegativeNumber(array $source, string $key, array &$errors, string $label): ?float
{
    $raw = trim((string) ($source[$key] ?? ''));
    if ($raw === '' || !is_numeric($raw) || (float) $raw < 0) {
        $errors[] = "{$label}ต้องเป็นตัวเลขไม่ติดลบ";
        return null;
    }
    return (float) $raw;
}

/** ตรวจรูปแบบเดือน 'YYYY-MM' และเป็นวันที่จริง */
function isValidPlanMonth(string $month): bool
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        return false;
    }
    [$year, $monthNumber] = array_map('intval', explode('-', $month));
    return checkdate($monthNumber, 1, $year);
}

// ===========================================================
// ขั้นที่ 1: อนุกรมรายสัปดาห์ (จำนวนที่เฉาะ, water_bags, meat_kg)
// เฉพาะสัปดาห์ที่มีแถว weekly_settlements และเฉาะ > 0
// ===========================================================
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
$hasSufficientData = $weekCount >= SIM_MIN_WEEKS_REQUIRED;

$waterRegression = null;
$meatRegression = null;
$avgRates = [];
$avgPrices = [];
$learnedCosts = [];
$defaultReceived = 0.0;
$defaultWaterPrice = 0.0;
$defaultMeatPrice = 0.0;
$costWindowStart = null;
$costWindowEnd = null;
$bagPackAmount = null;

if ($hasSufficientData) {
    // =======================================================
    // ขั้นที่ 2ก: linear regression (least squares) 2 สมการ
    // =======================================================
    $crackedSeries = array_column($weeklySeries, 'cracked');
    $waterBagsSeries = array_column($weeklySeries, 'water_bags');
    $meatKgSeries = array_column($weeklySeries, 'meat_kg');

    $waterRegression = leastSquaresRegression($crackedSeries, $waterBagsSeries);
    $meatRegression = leastSquaresRegression($crackedSeries, $meatKgSeries);

    // ค่าเฉลี่ยของ x (จำนวนที่เฉาะ/สัปดาห์) ของข้อมูลที่ใช้ฝึก — ใช้แปลสมการเป็น
    // "ภาษาคน" ที่จุดเฉลี่ย (ถูกต้องกว่าการใช้ 1/b หรือ b ตรงๆ เมื่อ intercept ไม่ใช่ 0)
    $meanCrackedPerWeek = array_sum($crackedSeries) / count($crackedSeries);
    $predictedWaterAtMean = predictLinear($waterRegression['a'], $waterRegression['b'], $meanCrackedPerWeek);
    $predictedMeatAtMean = predictLinear($meatRegression['a'], $meatRegression['b'], $meanCrackedPerWeek);
    $waterCoconutsPerBagAtMean = $predictedWaterAtMean > 0 ? safeRatio($meanCrackedPerWeek, $predictedWaterAtMean) : null;
    $meatKgPerCoconutAtMean = $predictedMeatAtMean > 0 ? safeRatio($predictedMeatAtMean, $meanCrackedPerWeek) : null;

    // อัตราต่อลูกแปรรูป (ค่า Z) สำหรับส่วน "ขายทั้งลูกหรือแปรรูป" — ค่าเดียวกับที่
    // ส่วน "วางแผนจากเป้ากำไร" ใช้ (อัตราเฉลี่ยต่อลูก ไม่ใช่ b/slope) เพื่อไม่ให้
    // สองส่วนสรุปขัดกัน (ดูคอมเมนต์ compareWholeVsProcess())
    $processUnitRates = [
        'water_bags_per_coconut' => $waterCoconutsPerBagAtMean !== null && $waterCoconutsPerBagAtMean > 0
            ? 1 / $waterCoconutsPerBagAtMean : 0.0,
        'meat_kg_per_coconut' => $meatKgPerCoconutAtMean ?? 0.0,
    ];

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
    $last8Weeks = array_slice($weeklySeries, -SIM_COST_WINDOW_WEEKS);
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
        'bag_per_unit' => $bagPackAmount !== null ? $bagPackAmount / SIM_WATER_BAG_PACK_SIZE : 0.0,
        'ice_fuel_per_week' => $costWindowWeekCount > 0 ? $iceFuelTotal / $costWindowWeekCount : 0.0,
    ];

    $defaultReceived = $costWindowWeekCount > 0
        ? round((float) $gardenCostTotals['total_coconuts'] / $costWindowWeekCount)
        : 0.0;

    $latestQuoteStmt = $pdo->prepare(
        'SELECT water_price_per_bag, meat_price_per_kg FROM weekly_price_quotes ORDER BY week_start_date DESC LIMIT 1'
    );
    $latestQuoteStmt->execute();
    $latestQuoteRow = $latestQuoteStmt->fetch();
    $defaultWaterPrice = $latestQuoteRow !== false && $latestQuoteRow['water_price_per_bag'] !== null
        ? (float) $latestQuoteRow['water_price_per_bag'] : 0.0;
    $defaultMeatPrice = $latestQuoteRow !== false && $latestQuoteRow['meat_price_per_kg'] !== null
        ? (float) $latestQuoteRow['meat_price_per_kg'] : 0.0;
}
// ข้อมูลเฉพาะของส่วน "อยากได้กำไรเดือนละเท่าไร" (ลูกต่อต้น, มะพร้าวที่รับเฉลี่ย/
// สัปดาห์, planResult, planAlternatives ฯลฯ) คำนวณผ่าน includes/plan_service.php
// (buildGoalPlan()) ด้านล่าง — จุดเดียวกับที่ public/dashboard.php เรียกใช้

// ===========================================================
// ขั้นที่ 3: ฟอร์ม "ลองสถานการณ์ของสัปดาห์" (GET)
// ===========================================================
$simErrors = [];
$simResult = null;
$compareResult = null;
$formSubmitted = $hasSufficientData && isset($_GET['received']);

if ($formSubmitted) {
    $formValues = [
        'received' => trim((string) ($_GET['received'] ?? '')),
        'whole_order' => trim((string) ($_GET['whole_order'] ?? '')),
        'whole_price' => trim((string) ($_GET['whole_price'] ?? '')),
        'water_price' => trim((string) ($_GET['water_price'] ?? '')),
        'meat_price' => trim((string) ($_GET['meat_price'] ?? '')),
    ];
    $received = readNonNegativeNumber($_GET, 'received', $simErrors, 'มะพร้าวที่คาดว่าจะรับ');
    $wholeOrder = readNonNegativeNumber($_GET, 'whole_order', $simErrors, 'ผู้ซื้อทั้งลูกสั่ง');
    $wholePrice = readNonNegativeNumber($_GET, 'whole_price', $simErrors, 'ราคาทั้งลูก');
    $waterPrice = readNonNegativeNumber($_GET, 'water_price', $simErrors, 'ราคาน้ำต่อถุง');
    $meatPrice = readNonNegativeNumber($_GET, 'meat_price', $simErrors, 'ราคาเนื้อขาวต่อ กก.');

    if (empty($simErrors) && $wholeOrder > $received) {
        $simErrors[] = 'จำนวนทั้งลูกที่ผู้ซื้อสั่งต้องไม่เกินจำนวนที่คาดว่าจะรับ';
    }
} else {
    $formValues = [
        'received' => number_format($defaultReceived, 0, '.', ''),
        'whole_order' => '1200',
        'whole_price' => '8',
        'water_price' => number_format($defaultWaterPrice, 2, '.', ''),
        'meat_price' => number_format($defaultMeatPrice, 2, '.', ''),
    ];
    $received = $defaultReceived;
    $wholeOrder = 1200.0;
    $wholePrice = 8.0;
    $waterPrice = $defaultWaterPrice;
    $meatPrice = $defaultMeatPrice;
}

if ($hasSufficientData && empty($simErrors)) {
    $simResult = simulateWeek(
        [
            'received' => $received,
            'whole_order' => $wholeOrder,
            'whole_price' => $wholePrice,
            'water_price' => $waterPrice,
            'meat_price' => $meatPrice,
        ],
        [
            'water_a' => $waterRegression['a'],
            'water_b' => $waterRegression['b'],
            'meat_a' => $meatRegression['a'],
            'meat_b' => $meatRegression['b'],
            'shell_per_cracked' => $avgRates['shell_per_cracked'],
            'skin_per_meat' => $avgRates['skin_per_meat'],
            'dried_meat_per_cracked' => $avgRates['dried_meat_per_cracked'],
            'husk_trucks_per_peeled' => $avgRates['husk_trucks_per_peeled'],
        ],
        $avgPrices,
        $learnedCosts
    );

    // =======================================================
    // ขั้นที่ 4: ขายทั้งลูกหรือแปรรูป
    // =======================================================
    $compareCostPerUnit = $learnedCosts['coconut_per_unit'] + $learnedCosts['peeling_per_unit'];
    $compareResult = compareWholeVsProcess(
        [
            'water_bags_per_coconut' => $processUnitRates['water_bags_per_coconut'],
            'meat_kg_per_coconut' => $processUnitRates['meat_kg_per_coconut'],
            'shell_per_cracked' => $avgRates['shell_per_cracked'],
            'skin_per_meat' => $avgRates['skin_per_meat'],
            'dried_meat_per_cracked' => $avgRates['dried_meat_per_cracked'],
        ],
        $avgPrices,
        $learnedCosts['bag_per_unit'],
        $compareCostPerUnit,
        $wholePrice,
        $waterPrice,
        $meatPrice
    );
}

// ===========================================================
// ส่วน "วางแผนจากเป้ากำไร" (id="plan") — ฟอร์ม GET แยกต่างหาก (plan_*)
// คำนวณผ่าน includes/plan_service.php (buildGoalPlan()) จุดเดียวกับที่
// public/dashboard.php ใช้ — ชื่อ query string และ anchor #plan คงเดิมทุกตัว
// ===========================================================
$planErrors = [];
$planResult = null;
$planAlternatives = null;
$coconutsPerTreeRate = 0.0;
$coconutsPerTreeSource = '';
$avgTreesPerDay = 0.0;
$avgWeeklyReceived = 0.0;
$planMonth = null;
$planTarget = null;
$planWeeks = PLAN_DEFAULT_WEEKS;
$planWholeOrderPerWeek = PLAN_DEFAULT_WHOLE_ORDER_PER_WEEK;
$planWholePrice = 8.0;
$planWaterPrice = $defaultWaterPrice;
$planMeatPrice = $defaultMeatPrice;
$planSubmitted = $hasSufficientData && isset($_GET['plan_month']);

if ($hasSufficientData) {
    $planMonthOverride = null;
    $planTargetOverride = null;
    $planOverrides = [];

    if ($planSubmitted) {
        // ลิงก์จากหน้าอื่น (เช่น dashboard.php) ส่งมาแค่ plan_month กับ plan_target
        // ช่องที่ไม่ได้ส่งมาให้ใช้ค่าเริ่มต้นเงียบๆ ไม่ถือเป็นข้อผิดพลาด ตรวจ/แจ้ง
        // error เฉพาะช่องที่ "มีค่าส่งมาแต่ไม่ถูกต้อง" เท่านั้น
        $planDefaultFormValues = [
            'plan_month' => '',
            'plan_target' => '',
            'plan_weeks' => (string) PLAN_DEFAULT_WEEKS,
            'plan_whole_order_per_week' => number_format(PLAN_DEFAULT_WHOLE_ORDER_PER_WEEK, 0, '.', ''),
            'plan_whole_price' => '8',
            'plan_water_price' => number_format($defaultWaterPrice, 2, '.', ''),
            'plan_meat_price' => number_format($defaultMeatPrice, 2, '.', ''),
        ];
        $planFormValues = [];
        foreach ($planDefaultFormValues as $key => $defaultValue) {
            $planFormValues[$key] = isset($_GET[$key]) ? trim((string) $_GET[$key]) : $defaultValue;
        }

        if (isValidPlanMonth($planFormValues['plan_month'])) {
            $planMonthOverride = $planFormValues['plan_month'];
        } else {
            $planErrors[] = 'เดือนเป้าหมายไม่ถูกต้อง';
        }

        if (isset($_GET['plan_target'])) {
            $planTargetOverride = readNonNegativeNumber($_GET, 'plan_target', $planErrors, 'เป้ากำไร');
        }

        if (isset($_GET['plan_weeks'])) {
            $planWeeksRaw = filter_var($planFormValues['plan_weeks'], FILTER_VALIDATE_INT);
            if ($planWeeksRaw === false || $planWeeksRaw < PLAN_WEEKS_MIN || $planWeeksRaw > PLAN_WEEKS_MAX) {
                $planErrors[] = 'จำนวนสัปดาห์ทำงานในเดือนต้องเป็น ' . PLAN_WEEKS_MIN . '-' . PLAN_WEEKS_MAX;
            } else {
                $planOverrides['weeks'] = $planWeeksRaw;
            }
        }

        if (isset($_GET['plan_whole_order_per_week'])) {
            $overrideValue = readNonNegativeNumber($_GET, 'plan_whole_order_per_week', $planErrors, 'ผู้ซื้อทั้งลูกรับต่อสัปดาห์');
            if ($overrideValue !== null) {
                $planOverrides['whole_order_per_week'] = $overrideValue;
            }
        }
        if (isset($_GET['plan_whole_price'])) {
            $overrideValue = readNonNegativeNumber($_GET, 'plan_whole_price', $planErrors, 'ราคาทั้งลูก');
            if ($overrideValue !== null) {
                $planOverrides['whole_price'] = $overrideValue;
            }
        }
        if (isset($_GET['plan_water_price'])) {
            $overrideValue = readNonNegativeNumber($_GET, 'plan_water_price', $planErrors, 'ราคาน้ำ');
            if ($overrideValue !== null) {
                $planOverrides['water_price'] = $overrideValue;
            }
        }
        if (isset($_GET['plan_meat_price'])) {
            $overrideValue = readNonNegativeNumber($_GET, 'plan_meat_price', $planErrors, 'ราคาเนื้อขาว');
            if ($overrideValue !== null) {
                $planOverrides['meat_price'] = $overrideValue;
            }
        }
    }

    if (empty($planErrors)) {
        $goalPlan = buildGoalPlan($pdo, $planMonthOverride, $planTargetOverride, $planOverrides);
        $planMonth = $goalPlan['plan_month'];
        $planTarget = $goalPlan['plan_target'];
        $planWeeks = $goalPlan['plan_weeks'];
        $planWholeOrderPerWeek = $goalPlan['plan_whole_order_per_week'];
        $planWholePrice = $goalPlan['plan_whole_price'];
        $planWaterPrice = $goalPlan['plan_water_price'];
        $planMeatPrice = $goalPlan['plan_meat_price'];
        $planResult = $goalPlan['result'];
        $planAlternatives = $goalPlan['alternatives'];
        $coconutsPerTreeRate = $goalPlan['coconuts_per_tree_rate'];
        $coconutsPerTreeSource = $goalPlan['coconuts_per_tree_source'];
        $avgTreesPerDay = $goalPlan['avg_trees_per_day'];
        $avgWeeklyReceived = $goalPlan['avg_weekly_received'];

        // ถ้าไม่ได้ส่งฟอร์มมา (เปิดหน้าครั้งแรก) ให้เติมฟอร์มด้วยค่าเริ่มต้นที่
        // buildGoalPlan() ใช้จริง — ถ้าส่งฟอร์มมาแล้ว ฟอร์มใช้ค่าที่ผู้ใช้กรอกเอง
        // (เก็บไว้ด้านบนแล้ว ไม่ต้องเขียนทับ เพื่อให้ตรงกับที่ผู้ใช้พิมพ์เป๊ะๆ)
        if (!$planSubmitted) {
            $planFormValues = [
                'plan_month' => $planMonth,
                'plan_target' => number_format($planTarget, 2, '.', ''),
                'plan_weeks' => (string) $planWeeks,
                'plan_whole_order_per_week' => number_format($planWholeOrderPerWeek, 0, '.', ''),
                'plan_whole_price' => '8',
                'plan_water_price' => number_format($planWaterPrice, 2, '.', ''),
                'plan_meat_price' => number_format($planMeatPrice, 2, '.', ''),
            ];
        }
    }
} else {
    $planFormValues = [
        'plan_month' => '',
        'plan_target' => number_format(PLAN_DEFAULT_TARGET_PROFIT, 2, '.', ''),
        'plan_weeks' => (string) PLAN_DEFAULT_WEEKS,
        'plan_whole_order_per_week' => number_format(PLAN_DEFAULT_WHOLE_ORDER_PER_WEEK, 0, '.', ''),
        'plan_whole_price' => '8',
        'plan_water_price' => number_format($defaultWaterPrice, 2, '.', ''),
        'plan_meat_price' => number_format($defaultMeatPrice, 2, '.', ''),
    ];
}

// ===========================================================
// โหมดแสดงผล: "goal" (อยากได้กำไรเดือนละเท่าไร) หรือ "week" (สัปดาห์นี้จะได้
// เท่าไร) — เป็นเพียงการเลือกส่วนที่จะแสดงผล ไม่มีผลต่อการคำนวณใดๆ ข้างบนนี้
// ===========================================================
$weekParamsPresent = isset($_GET['received']);
$planParamsPresent = isset($_GET['plan_month']);
if (isset($_GET['mode']) && $_GET['mode'] === 'week') {
    $activeMode = 'week';
} elseif (isset($_GET['mode']) && $_GET['mode'] === 'goal') {
    $activeMode = 'goal';
} elseif ($weekParamsPresent && !$planParamsPresent) {
    $activeMode = 'week';
} else {
    $activeMode = 'goal';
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
        <h1 class="section-title">วางแผนจากเป้าหมาย</h1>
        <p class="form-hint">ใส่เป้าหมายหรือสถานการณ์ของสัปดาห์ ระบบคำนวณจากข้อมูลที่บันทึกไว้ว่าควรทำอะไร</p>
    </div>
</div>

<?php if (!$hasSufficientData): ?>
    <div class="card">
        <p class="goal-seeking-status">
            ข้อมูลยังไม่พอสำหรับเรียนรู้อัตราผลผลิต (มีสัปดาห์ที่ใช้ได้ <?= $weekCount ?> สัปดาห์
            ต้องการอย่างน้อย <?= SIM_MIN_WEEKS_REQUIRED ?> สัปดาห์)
        </p>
    </div>
<?php else: ?>

    <div class="mode-switch" data-reveal>
        <a href="production-simulator.php?mode=goal" class="mode-switch__btn<?= $activeMode === 'goal' ? ' is-active' : '' ?>">
            <strong>อยากได้กำไรเดือนละเท่าไร</strong>
            <span>ใส่เป้ากำไรรายเดือน ดูว่าต้องใช้มะพร้าวเท่าไรถึงจะถึงเป้า</span>
        </a>
        <a href="production-simulator.php?mode=week" class="mode-switch__btn<?= $activeMode === 'week' ? ' is-active' : '' ?>">
            <strong>สัปดาห์นี้จะได้เท่าไร</strong>
            <span>ใส่สถานการณ์ของสัปดาห์นี้ ดูกำไรที่คาดและควรขายทางไหน</span>
        </a>
    </div>

    <?php if ($activeMode === 'goal'): ?>
    <section class="card" id="plan" data-reveal>
        <h2 class="section-title">อยากได้กำไรเดือนละเท่าไร</h2>
        <p class="form-hint">ใส่เดือนเป้าหมายและเป้ากำไร ระบบคำนวณย้อนว่าต้องใช้มะพร้าวและทุกอย่างในกระบวนการเท่าไร</p>

        <form method="get" action="production-simulator.php#plan" class="production-sim-form">
            <div class="form-group">
                <label for="plan_month_input">เดือนเป้าหมาย</label>
                <input type="month" id="plan_month_input" name="plan_month"
                       value="<?= htmlspecialchars($planFormValues['plan_month']) ?>" required>
            </div>
            <div class="form-group">
                <label for="plan_target_input">เป้ากำไร (บาท)</label>
                <input type="number" id="plan_target_input" name="plan_target" min="0" step="0.01"
                       value="<?= htmlspecialchars($planFormValues['plan_target']) ?>" required>
            </div>
            <details class="disclosure">
                <summary>ปรับค่าอื่นๆ</summary>
                <div class="form-group">
                    <label for="plan_weeks_input">จำนวนสัปดาห์ทำงานในเดือน</label>
                    <input type="number" id="plan_weeks_input" name="plan_weeks" min="<?= PLAN_WEEKS_MIN ?>" max="<?= PLAN_WEEKS_MAX ?>" step="1"
                           value="<?= htmlspecialchars($planFormValues['plan_weeks']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="plan_whole_order_per_week_input">ผู้ซื้อทั้งลูกรับต่อสัปดาห์ (ลูก)</label>
                    <input type="number" id="plan_whole_order_per_week_input" name="plan_whole_order_per_week" min="0" step="1"
                           value="<?= htmlspecialchars($planFormValues['plan_whole_order_per_week']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="plan_whole_price_input">ราคาทั้งลูก (บาท/ลูก)</label>
                    <input type="number" id="plan_whole_price_input" name="plan_whole_price" min="0" step="0.01"
                           value="<?= htmlspecialchars($planFormValues['plan_whole_price']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="plan_water_price_input">ราคาน้ำต่อถุง (บาท)</label>
                    <input type="number" id="plan_water_price_input" name="plan_water_price" min="0" step="0.01"
                           value="<?= htmlspecialchars($planFormValues['plan_water_price']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="plan_meat_price_input">ราคาเนื้อขาวต่อ กก. (บาท)</label>
                    <input type="number" id="plan_meat_price_input" name="plan_meat_price" min="0" step="0.01"
                           value="<?= htmlspecialchars($planFormValues['plan_meat_price']) ?>" required>
                </div>
            </details>
            <button type="submit" class="btn btn-primary">วางแผน</button>
        </form>

        <?php if (!empty($planErrors)): ?>
            <div class="alert alert-error">
                กรุณาแก้ไขก่อนวางแผน
                <ul>
                    <?php foreach ($planErrors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php elseif ($planResult !== null): ?>
            <?php
            $planN = $planResult['required_n_month'];
            $planWorkDaysTotal = $planWeeks * PLAN_WORK_DAYS_PER_WEEK;
            $planPerWeek = $planWeeks > 0 ? $planN / $planWeeks : 0.0;
            $planPerWorkDay = $planWorkDaysTotal > 0 ? $planN / $planWorkDaysTotal : 0.0;
            $wholePerWeek = $planWeeks > 0 ? $planResult['whole_sold_month'] / $planWeeks : 0.0;
            $wholePerWorkDay = $planWorkDaysTotal > 0 ? $planResult['whole_sold_month'] / $planWorkDaysTotal : 0.0;
            $processPerWeek = $planWeeks > 0 ? $planResult['process_count_month'] / $planWeeks : 0.0;
            $processPerWorkDay = $planWorkDaysTotal > 0 ? $planResult['process_count_month'] / $planWorkDaysTotal : 0.0;
            $treesNeeded = $coconutsPerTreeRate > 0 ? $planN / $coconutsPerTreeRate : null;
            $climbingDays = ($treesNeeded !== null && $avgTreesPerDay > 0) ? $treesNeeded / $avgTreesPerDay : null;
            $peelingDays = PEELER_CAPACITY_PER_DAY > 0 ? $planN / PEELER_CAPACITY_PER_DAY : 0.0;
            $bagsNeeded = ceil($planResult['water_bags']);
            $packsNeeded = ceil($planResult['water_bags'] / SIM_WATER_BAG_PACK_SIZE);
            ?>

            <div class="summary-box<?= $planResult['feasible'] ? '' : ' summary-box--negative' ?>" data-reveal>
                <?php if ($planResult['feasible']): ?>
                    <p>ถ้าอยากได้กำไร <strong><?= number_format($planTarget, 2) ?> บาท</strong> ต้องใช้มะพร้าวประมาณ
                        <strong><?= number_format($planN, 0) ?> ลูก</strong> (สัปดาห์ละ <?= number_format($planPerWeek, 0) ?> ลูก)</p>
                <?php else: ?>
                    <p>เป้า <strong><?= number_format($planTarget, 2) ?> บาท</strong> ทำไม่ได้ที่ราคานี้
                        ได้สูงสุดประมาณ <strong><?= number_format($planResult['max_achievable_profit'], 2) ?> บาท</strong></p>
                    <p>
                        <?php if ($planAlternatives['required_meat_price'] !== null): ?>
                            ถ้าอยากถึงเป้า ราคาเนื้อขาวต้องถึงประมาณ <strong><?= number_format($planAlternatives['required_meat_price'], 2) ?> บาท/กก.</strong>
                        <?php else: ?>
                            ไม่สามารถประมาณราคาเนื้อขาวที่ต้องใช้ได้จากข้อมูลปัจจุบัน
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="stat-grid" data-reveal>
                <div class="stat-card">
                    <p class="stat-card__label">มะพร้าวต่อสัปดาห์</p>
                    <p class="stat-card__value"><?= number_format($planPerWeek, 0) ?> <span>ลูก</span></p>
                </div>
                <div class="stat-card<?= $planResult['profit'] >= 0 ? '' : ' stat-card--negative' ?>">
                    <p class="stat-card__label">กำไรที่คาด</p>
                    <p class="stat-card__value"><?= number_format($planResult['profit'], 2) ?> <span>บาท</span></p>
                </div>
                <div class="stat-card">
                    <p class="stat-card__label">ต้นที่ต้องขึ้น</p>
                    <p class="stat-card__value"><?= $treesNeeded !== null ? number_format($treesNeeded, 0) : '-' ?> <span>ต้น</span></p>
                </div>
                <div class="stat-card">
                    <p class="stat-card__label">ถุงน้ำ</p>
                    <p class="stat-card__value"><?= number_format($bagsNeeded, 0) ?> <span>ใบ</span></p>
                </div>
            </div>

            <details class="disclosure">
                <summary>ดูรายละเอียดทั้งหมด</summary>

                <h3 class="chart-title">ก. มะพร้าวที่ต้องใช้</h3>
                <div class="goal-seeking-table-wrap">
                    <table>
                        <thead>
                            <tr><th></th><th>ต่อเดือน</th><th>ต่อสัปดาห์</th><th>ต่อวันทำงาน (<?= PLAN_WORK_DAYS_PER_WEEK ?> วัน)</th></tr>
                        </thead>
                        <tbody>
                            <tr class="table-total">
                                <th>รวม (N)</th>
                                <td class="amount-cell"><?= number_format($planN, 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($planPerWeek, 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($planPerWorkDay, 0) ?> ลูก</td>
                            </tr>
                            <tr>
                                <th>ขายทั้งลูก</th>
                                <td class="amount-cell"><?= number_format($planResult['whole_sold_month'], 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($wholePerWeek, 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($wholePerWorkDay, 0) ?> ลูก</td>
                            </tr>
                            <tr>
                                <th>แปรรูป</th>
                                <td class="amount-cell"><?= number_format($planResult['process_count_month'], 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($processPerWeek, 0) ?> ลูก</td>
                                <td class="amount-cell"><?= number_format($processPerWorkDay, 0) ?> ลูก</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h3 class="chart-title">ข. สิ่งที่จะได้</h3>
                <div class="goal-seeking-table-wrap">
                    <table>
                        <tbody>
                            <tr><th>ถุงน้ำ</th><td class="amount-cell"><?= number_format($planResult['water_bags'], 1) ?> ถุง</td></tr>
                            <tr><th>เนื้อขาว</th><td class="amount-cell"><?= number_format($planResult['meat_kg'], 1) ?> กก.</td></tr>
                            <tr><th>กะลา</th><td class="amount-cell"><?= number_format($planResult['shell_kg'], 1) ?> กก.</td></tr>
                            <tr><th>ผิว</th><td class="amount-cell"><?= number_format($planResult['skin_kg'], 1) ?> กก.</td></tr>
                            <tr><th>เนื้อแห้ง</th><td class="amount-cell"><?= number_format($planResult['dried_meat_kg'], 1) ?> กก.</td></tr>
                            <tr><th>เปลือก</th><td class="amount-cell"><?= number_format($planResult['husk_trucks'], 2) ?> คัน</td></tr>
                        </tbody>
                    </table>
                </div>

                <h3 class="chart-title">ค. สิ่งที่ต้องใช้</h3>
                <div class="goal-seeking-table-wrap">
                    <table>
                        <tbody>
                            <tr>
                                <th>ต้นที่ต้องขึ้น</th>
                                <td class="amount-cell">
                                    <?= $treesNeeded !== null ? number_format($treesNeeded, 0) . ' ต้น' : 'คำนวณไม่ได้ (ไม่มีอัตราลูกต่อต้น)' ?>
                                </td>
                            </tr>
                            <tr><td colspan="2" class="expense-detail">อัตราลูกต่อต้นที่ใช้: <?= number_format($coconutsPerTreeRate, 2) ?> ลูก/ต้น (<?= htmlspecialchars($coconutsPerTreeSource) ?>)</td></tr>
                            <tr>
                                <th>วันขึ้นมะพร้าว</th>
                                <td class="amount-cell">
                                    <?= $climbingDays !== null ? number_format($climbingDays, 1) . ' วัน' : 'คำนวณไม่ได้ (ไม่มีอัตราต้น/วัน)' ?>
                                </td>
                            </tr>
                            <tr><td colspan="2" class="expense-detail">ต้นเฉลี่ยต่อวันที่ใช้: <?= number_format($avgTreesPerDay, 1) ?> ต้น/วัน (จาก <?= SIM_COST_WINDOW_WEEKS ?> สัปดาห์ทำงานล่าสุด)</td></tr>
                            <tr><th>วันปลอก</th><td class="amount-cell"><?= number_format($peelingDays, 1) ?> วัน (ที่ <?= PEELER_CAPACITY_PER_DAY ?> ลูก/วัน/คนปลอก)</td></tr>
                            <tr><th>ถุงน้ำ</th><td class="amount-cell"><?= number_format($bagsNeeded, 0) ?> ใบ (<?= number_format($packsNeeded, 0) ?> แพ็ค)</td></tr>
                        </tbody>
                    </table>
                </div>

                <h3 class="chart-title">ง. รายรับ ต้นทุน และกำไรที่คาด</h3>
                <div class="dashboard-columns">
                    <div>
                        <table>
                            <tbody>
                                <tr><th>ทั้งลูก</th><td class="amount-cell"><?= number_format($planResult['revenue']['whole_coconut'], 2) ?> บาท</td></tr>
                                <tr><th>น้ำ</th><td class="amount-cell"><?= number_format($planResult['revenue']['water'], 2) ?> บาท</td></tr>
                                <tr><th>เนื้อขาว</th><td class="amount-cell"><?= number_format($planResult['revenue']['meat'], 2) ?> บาท</td></tr>
                                <tr><th>กะลา</th><td class="amount-cell"><?= number_format($planResult['revenue']['shell'], 2) ?> บาท</td></tr>
                                <tr><th>เปลือก</th><td class="amount-cell"><?= number_format($planResult['revenue']['husk'], 2) ?> บาท</td></tr>
                                <tr><th>เนื้อแห้ง</th><td class="amount-cell"><?= number_format($planResult['revenue']['dried_meat'], 2) ?> บาท</td></tr>
                                <tr><th>ผิว</th><td class="amount-cell"><?= number_format($planResult['revenue']['skin'], 2) ?> บาท</td></tr>
                                <tr class="table-total"><th>รวมรายรับ</th><td class="amount-cell"><?= number_format($planResult['total_revenue'], 2) ?> บาท</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div>
                        <table>
                            <tbody>
                                <tr><th>มะพร้าว</th><td class="amount-cell"><?= number_format($planResult['cost']['coconut'], 2) ?> บาท</td></tr>
                                <tr><th>ค่าปลอก</th><td class="amount-cell"><?= number_format($planResult['cost']['peeling'], 2) ?> บาท</td></tr>
                                <tr><th>ถุงน้ำ</th><td class="amount-cell"><?= number_format($planResult['cost']['water_bags'], 2) ?> บาท</td></tr>
                                <tr><th>น้ำแข็ง+น้ำมัน</th><td class="amount-cell"><?= number_format($planResult['cost']['ice_fuel'], 2) ?> บาท</td></tr>
                                <tr class="table-total"><th>รวมต้นทุน</th><td class="amount-cell"><?= number_format($planResult['total_cost'], 2) ?> บาท</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <h3 class="chart-title">
                    จ. ทางเลือกถ้าใช้มะพร้าวเท่าค่าเฉลี่ยต่อสัปดาห์ในอดีต
                    (<?= number_format($avgWeeklyReceived, 0) ?> ลูก/สัปดาห์ &times; <?= $planWeeks ?> สัปดาห์ = <?= number_format($planAlternatives['fixed_n'], 0) ?> ลูก/เดือน)
                </h3>
                <ul>
                    <li>
                        ราคาเนื้อขาวต้องถึง:
                        <?= $planAlternatives['required_meat_price'] !== null
                            ? number_format($planAlternatives['required_meat_price'], 2) . ' บาท/กก.'
                            : 'คำนวณไม่ได้ (ไม่มีส่วนแปรรูปที่ปริมาณนี้ หรือราคาเนื้อขาวไม่มีผลต่อกำไร)' ?>
                    </li>
                    <li>
                        ผู้ซื้อทั้งลูกต้องรับต่อสัปดาห์:
                        <?php if ($planAlternatives['whole_alone_insufficient']): ?>
                            ทางนี้อย่างเดียวไม่พอ (รับได้สูงสุด <?= number_format($planAlternatives['max_whole_allowed_per_week'], 0) ?> ลูก/สัปดาห์ ที่ 40% ของมะพร้าว)
                        <?php else: ?>
                            <?= number_format($planAlternatives['required_whole_per_week'], 0) ?> ลูก/สัปดาห์
                        <?php endif; ?>
                    </li>
                </ul>
            </details>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($activeMode === 'week'): ?>
    <section class="card" data-reveal>
        <h2 class="section-title">สัปดาห์นี้จะได้เท่าไร</h2>
        <p class="form-hint">ใส่มะพร้าวที่คาดว่าจะรับและราคาต่างๆ ของสัปดาห์นี้ ระบบคำนวณปริมาณ รายรับ และกำไรที่คาด</p>

        <form method="get" action="production-simulator.php" class="production-sim-form">
            <div class="form-group">
                <label for="sim_received">มะพร้าวที่คาดว่าจะรับ (ลูก)</label>
                <input type="number" id="sim_received" name="received" min="0" step="1"
                       value="<?= htmlspecialchars($formValues['received']) ?>" required>
            </div>
            <div class="form-group">
                <label for="sim_whole_order">ผู้ซื้อทั้งลูกสั่ง (ลูก)</label>
                <input type="number" id="sim_whole_order" name="whole_order" min="0" step="1"
                       value="<?= htmlspecialchars($formValues['whole_order']) ?>" required>
            </div>
            <div class="form-group">
                <label for="sim_whole_price">ราคาทั้งลูก (บาท/ลูก)</label>
                <input type="number" id="sim_whole_price" name="whole_price" min="0" step="0.01"
                       value="<?= htmlspecialchars($formValues['whole_price']) ?>" required>
            </div>
            <div class="form-group">
                <label for="sim_water_price">ราคาน้ำต่อถุง (บาท)</label>
                <input type="number" id="sim_water_price" name="water_price" min="0" step="0.01"
                       value="<?= htmlspecialchars($formValues['water_price']) ?>" required>
            </div>
            <div class="form-group">
                <label for="sim_meat_price">ราคาเนื้อขาวต่อ กก. (บาท)</label>
                <input type="number" id="sim_meat_price" name="meat_price" min="0" step="0.01"
                       value="<?= htmlspecialchars($formValues['meat_price']) ?>" required>
            </div>
            <button type="submit" class="btn btn-primary">คำนวณ</button>
        </form>

        <?php if (!empty($simErrors)): ?>
            <div class="alert alert-error">
                กรุณาแก้ไขก่อนคำนวณ
                <ul>
                    <?php foreach ($simErrors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php elseif ($simResult !== null): ?>
            <div class="summary-box<?= $simResult['profit'] >= 0 ? '' : ' summary-box--negative' ?>" data-reveal>
                <p>สัปดาห์นี้คาดว่าเหลือประมาณ <strong><?= number_format($simResult['profit'], 2) ?> บาท</strong>
                    ต้องเตรียมถุงน้ำ <strong><?= number_format(ceil($simResult['water_bags']), 0) ?> ใบ</strong></p>
                <?php if ($compareResult !== null): ?>
                    <?php
                    $diff = $compareResult['difference'];
                    $absDiff = number_format(abs($diff), 2);
                    $processNetPerUnit = $compareResult['process_profit_per_unit_net'];
                    $absProcessLoss = number_format(abs($processNetPerUnit), 2);
                    ?>
                    <p>
                        <?php if ($processNetPerUnit < 0): ?>
                            ที่ราคานี้ แปรรูปขาดทุนลูกละ <strong><?= $absProcessLoss ?> บาท</strong>
                            กำไรมาจากการขายทั้งลูก ถ้าผู้ซื้อรับเพิ่มได้ ควรขายทั้งลูกให้มากที่สุด
                        <?php elseif (abs($diff) < 0.005): ?>
                            ที่ราคาสัปดาห์นี้ ขายทั้งลูกกับแปรรูปได้รายรับต่อลูกเท่ากันพอดี
                        <?php elseif ($diff > 0): ?>
                            ที่ราคาสัปดาห์นี้ ขายทั้งลูกได้มากกว่าแปรรูปลูกละ <strong><?= $absDiff ?> บาท</strong>
                            ถ้าผู้ซื้อรับเพิ่มได้ ควรขายทั้งลูกให้มากที่สุด
                        <?php else: ?>
                            ที่ราคาสัปดาห์นี้ แปรรูปได้มากกว่าขายทั้งลูกลูกละ <strong><?= $absDiff ?> บาท</strong>
                            ควรเน้นแปรรูปมากกว่าขายทั้งลูก
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="stat-grid" data-reveal>
                <div class="stat-card<?= $simResult['profit'] >= 0 ? '' : ' stat-card--negative' ?>">
                    <p class="stat-card__label">กำไรที่คาด</p>
                    <p class="stat-card__value"><?= number_format($simResult['profit'], 2) ?> <span>บาท</span></p>
                </div>
                <div class="stat-card">
                    <p class="stat-card__label">ถุงน้ำ</p>
                    <p class="stat-card__value"><?= number_format($simResult['water_bags'], 1) ?> <span>ถุง</span></p>
                </div>
                <div class="stat-card">
                    <p class="stat-card__label">เนื้อขาว</p>
                    <p class="stat-card__value"><?= number_format($simResult['meat_kg'], 1) ?> <span>กก.</span></p>
                </div>
                <div class="stat-card">
                    <p class="stat-card__label">มะพร้าวที่แปรรูป</p>
                    <p class="stat-card__value"><?= number_format($simResult['process_count'], 0) ?> <span>ลูก</span></p>
                </div>
            </div>

            <details class="disclosure">
                <summary>ดูรายละเอียดทั้งหมด</summary>

                <h3 class="chart-title">ปริมาณที่คาดว่าจะได้</h3>
                <div class="goal-seeking-table-wrap">
                    <table>
                        <tbody>
                            <tr><th>แปรรูป</th><td class="amount-cell"><?= number_format($simResult['process_count'], 0) ?> ลูก</td></tr>
                            <tr><th>ถุงน้ำ</th><td class="amount-cell"><?= number_format($simResult['water_bags'], 1) ?> ถุง</td></tr>
                            <tr><th>เนื้อขาว</th><td class="amount-cell"><?= number_format($simResult['meat_kg'], 1) ?> กก.</td></tr>
                            <tr><th>กะลา</th><td class="amount-cell"><?= number_format($simResult['shell_kg'], 1) ?> กก.</td></tr>
                            <tr><th>ผิว</th><td class="amount-cell"><?= number_format($simResult['skin_kg'], 1) ?> กก.</td></tr>
                            <tr><th>เนื้อแห้ง</th><td class="amount-cell"><?= number_format($simResult['dried_meat_kg'], 1) ?> กก.</td></tr>
                            <tr><th>เปลือก (คิดเป็นสัดส่วน)</th><td class="amount-cell"><?= number_format($simResult['husk_trucks'], 2) ?> คัน (เทียบสัดส่วนของคันเดียว)</td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="pending-note">สิ่งที่ต้องเตรียม: ถุงน้ำประมาณ <?= number_format(ceil($simResult['water_bags']), 0) ?> ใบ</p>

                <div class="dashboard-columns">
                    <div>
                        <h3 class="chart-title">รายรับแยกสินค้า</h3>
                        <table>
                            <tbody>
                                <tr><th>ทั้งลูก</th><td class="amount-cell"><?= number_format($simResult['revenue']['whole_coconut'], 2) ?> บาท</td></tr>
                                <tr><th>น้ำ</th><td class="amount-cell"><?= number_format($simResult['revenue']['water'], 2) ?> บาท</td></tr>
                                <tr><th>เนื้อขาว</th><td class="amount-cell"><?= number_format($simResult['revenue']['meat'], 2) ?> บาท</td></tr>
                                <tr><th>กะลา</th><td class="amount-cell"><?= number_format($simResult['revenue']['shell'], 2) ?> บาท</td></tr>
                                <tr><th>เปลือก</th><td class="amount-cell"><?= number_format($simResult['revenue']['husk'], 2) ?> บาท</td></tr>
                                <tr><th>เนื้อแห้ง</th><td class="amount-cell"><?= number_format($simResult['revenue']['dried_meat'], 2) ?> บาท</td></tr>
                                <tr><th>ผิว</th><td class="amount-cell"><?= number_format($simResult['revenue']['skin'], 2) ?> บาท</td></tr>
                                <tr class="table-total"><th>รวมรายรับ</th><td class="amount-cell"><?= number_format($simResult['total_revenue'], 2) ?> บาท</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div>
                        <h3 class="chart-title">ต้นทุนแยกรายการ</h3>
                        <table>
                            <tbody>
                                <tr><th>มะพร้าว</th><td class="amount-cell"><?= number_format($simResult['cost']['coconut'], 2) ?> บาท</td></tr>
                                <tr><th>ค่าปลอก</th><td class="amount-cell"><?= number_format($simResult['cost']['peeling'], 2) ?> บาท</td></tr>
                                <tr><th>ถุงน้ำ</th><td class="amount-cell"><?= number_format($simResult['cost']['water_bags'], 2) ?> บาท</td></tr>
                                <tr><th>น้ำแข็ง+น้ำมัน</th><td class="amount-cell"><?= number_format($simResult['cost']['ice_fuel'], 2) ?> บาท</td></tr>
                                <tr class="table-total"><th>รวมต้นทุน</th><td class="amount-cell"><?= number_format($simResult['total_cost'], 2) ?> บาท</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php if ($compareResult !== null): ?>
                    <h3 class="chart-title">ขายทั้งลูกหรือแปรรูป</h3>
                    <p class="goal-seeking-note">
                        รายรับต่อลูกแปรรูปคิดจากอัตราเฉลี่ยต่อลูก (ค่า Z) ชุดเดียวกับที่ใช้ในส่วน "อยากได้กำไรเดือนละเท่าไร"
                        ต้นทุนมะพร้าวและค่าปลอกต่อลูก <?= number_format($compareCostPerUnit, 2) ?> บาท เท่ากันทั้งสองทาง
                    </p>
                    <div class="goal-seeking-table-wrap">
                        <table>
                            <thead>
                                <tr><th></th><th>รายรับต่อลูก</th><th>กำไรต่อลูก (หักต้นทุนมะพร้าว+ค่าปลอกแล้ว)</th></tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <th>ขายทั้งลูก</th>
                                    <td class="amount-cell"><?= number_format($compareResult['whole_profit_per_unit'], 2) ?> บาท/ลูก</td>
                                    <td class="amount-cell"><?= number_format($compareResult['whole_profit_per_unit_net'], 2) ?> บาท/ลูก</td>
                                </tr>
                                <tr>
                                    <th>แปรรูป (หักค่าถุงต่อลูกแล้ว)</th>
                                    <td class="amount-cell"><?= number_format($compareResult['process_profit_per_unit'], 2) ?> บาท/ลูก</td>
                                    <td class="amount-cell"><?= number_format($compareResult['process_profit_per_unit_net'], 2) ?> บาท/ลูก</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="goal-seeking-note">
                        ราคาเนื้อขาวจุดคุ้มทุน (ราคาน้ำและอื่นๆ คงที่ตามที่กรอก):
                    </p>
                    <ul>
                        <li>
                            ราคาที่ทำให้แปรรูปไม่ขาดทุน (รายรับต่อลูกแปรรูป = ต้นทุนต่อลูก):
                            <?= $compareResult['breakeven_meat_price_no_loss'] !== null
                                ? number_format($compareResult['breakeven_meat_price_no_loss'], 2) . ' บาท/กก.'
                                : 'คำนวณไม่ได้ (อัตราเนื้อขาว/ลูกไม่เป็นบวก)' ?>
                        </li>
                        <li>
                            ราคาที่ทำให้แปรรูปได้เท่ากับขายทั้งลูก:
                            <?= $compareResult['breakeven_meat_price_vs_whole'] !== null
                                ? number_format($compareResult['breakeven_meat_price_vs_whole'], 2) . ' บาท/กก.'
                                : 'คำนวณไม่ได้ (อัตราเนื้อขาว/ลูกไม่เป็นบวก)' ?>
                        </li>
                    </ul>
                    <p class="goal-seeking-note">
                        หมายเหตุ: ขายทั้งลูกได้ไม่เกินจำนวนที่ผู้ซื้อสั่งในสัปดาห์นั้น และมะพร้าวบางลูกอาจขายทั้งลูกไม่ได้ตามขนาด
                        (เปรียบเทียบนี้จึงเป็นค่าต่อลูกส่วนเพิ่ม ไม่ใช่คำแนะนำให้เปลี่ยนทุกลูกไปทางเดียว)
                    </p>
                <?php endif; ?>
            </details>
        <?php endif; ?>
    </section>
    <?php endif; ?>

<?php endif; ?>

<details class="disclosure">
    <summary>ระบบคิดอย่างไร</summary>

    <?php if ($hasSufficientData): ?>
    <section class="card" data-reveal>
        <h2 class="section-title">อัตราผลผลิตที่ระบบเรียนรู้จากข้อมูล</h2>

        <h3 class="chart-title">ก. เส้นถดถอยเชิงเส้น (least squares) จาก <?= $weekCount ?> สัปดาห์ที่มีข้อมูลครบ</h3>
        <div class="goal-seeking-table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>สมการ</th>
                        <th>a (intercept)</th>
                        <th>b (slope)</th>
                        <th>R&sup2;</th>
                        <th>แปลเป็นภาษาคน</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>ถุงน้ำ = a + b &times; จำนวนที่เฉาะ</td>
                        <td class="amount-cell"><?= number_format($waterRegression['a'], 4) ?></td>
                        <td class="amount-cell"><?= number_format($waterRegression['b'], 4) ?></td>
                        <td class="amount-cell"><?= number_format($waterRegression['r_squared'], 4) ?></td>
                        <td>
                            <?= $waterCoconutsPerBagAtMean !== null
                                ? 'ที่ปริมาณเฉาะเฉลี่ย ' . number_format($meanCrackedPerWeek, 0) . ' ลูก/สัปดาห์ ได้ประมาณ '
                                    . number_format($predictedWaterAtMean, 1) . ' ถุง เฉลี่ยราว '
                                    . number_format($waterCoconutsPerBagAtMean, 1) . ' ลูกต่อน้ำ 1 ถุง'
                                : 'คำนวณค่าเฉลี่ยต่อลูกไม่ได้ (ค่าที่ทำนาย ณ จำนวนเฉาะเฉลี่ยไม่เป็นบวก)' ?>
                        </td>
                    </tr>
                    <tr>
                        <td>เนื้อขาว (กก.) = a + b &times; จำนวนที่เฉาะ</td>
                        <td class="amount-cell"><?= number_format($meatRegression['a'], 4) ?></td>
                        <td class="amount-cell"><?= number_format($meatRegression['b'], 4) ?></td>
                        <td class="amount-cell"><?= number_format($meatRegression['r_squared'], 4) ?></td>
                        <td>
                            <?= $meatKgPerCoconutAtMean !== null
                                ? 'ที่ปริมาณเฉาะเฉลี่ย ' . number_format($meanCrackedPerWeek, 0) . ' ลูก/สัปดาห์ ได้ประมาณ '
                                    . number_format($predictedMeatAtMean, 1) . ' กก. เฉลี่ยราว '
                                    . number_format($meatKgPerCoconutAtMean, 4) . ' กก. ต่อลูกที่เฉาะ'
                                : 'คำนวณค่าเฉลี่ยต่อลูกไม่ได้ (ค่าที่ทำนาย ณ จำนวนเฉาะเฉลี่ยไม่เป็นบวก)' ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="goal-seeking-note">R&sup2; ยิ่งใกล้ 1 แปลว่าเส้นตรงนี้อธิบายข้อมูลได้ดี ยิ่งใกล้ 0 แปลว่าทำนายได้ไม่แม่น</p>
        <p class="goal-seeking-note">b คือจำนวนที่เพิ่มขึ้นต่อการเฉาะเพิ่ม 1 ลูก ส่วนค่าเฉลี่ยต่อลูกดูจากคอลัมน์แปลเป็นภาษาคน</p>

        <h3 class="chart-title">ข. อัตราเฉลี่ยจากยอดรวมทั้งช่วงข้อมูล</h3>
        <p class="goal-seeking-note">ใช้วิธีนี้เพราะสินค้ากลุ่มนี้ขายเป็นก้อน ไม่ได้ขายทุกสัปดาห์ จึงเฉลี่ยจากยอดสะสมทั้งหมดแทนการถดถอยรายสัปดาห์</p>
        <div class="goal-seeking-table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>สินค้า</th>
                        <th>อัตราเฉลี่ย</th>
                        <th>ราคาเฉลี่ยจากยอดขายจริง</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>กะลา</td>
                        <td class="amount-cell"><?= number_format($avgRates['shell_per_cracked'], 4) ?> กก. ต่อลูกที่เฉาะ</td>
                        <td class="amount-cell"><?= number_format($avgPrices['shell'], 2) ?> บาท/กก.</td>
                    </tr>
                    <tr>
                        <td>ผิว</td>
                        <td class="amount-cell"><?= number_format($avgRates['skin_per_meat'], 4) ?> กก. ต่อ กก. เนื้อขาว</td>
                        <td class="amount-cell"><?= number_format($avgPrices['skin'], 2) ?> บาท/กก.</td>
                    </tr>
                    <tr>
                        <td>เนื้อแห้ง</td>
                        <td class="amount-cell"><?= number_format($avgRates['dried_meat_per_cracked'], 4) ?> กก. ต่อลูกที่เฉาะ</td>
                        <td class="amount-cell"><?= number_format($avgPrices['dried_meat'], 2) ?> บาท/กก.</td>
                    </tr>
                    <tr>
                        <td>เปลือก</td>
                        <td class="amount-cell"><?= number_format($avgRates['husk_trucks_per_peeled'], 6) ?> คัน ต่อลูกที่ปลอก</td>
                        <td class="amount-cell"><?= number_format($avgPrices['husk'], 2) ?> บาท/คัน</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h3 class="chart-title">ค. ต้นทุนจาก <?= SIM_COST_WINDOW_WEEKS ?> สัปดาห์ทำงานล่าสุด (<?= htmlspecialchars($costWindowStart) ?> ถึง <?= htmlspecialchars($costWindowEnd) ?>)</h3>
        <div class="goal-seeking-table-wrap">
            <table>
                <tbody>
                    <tr><th>ต้นทุนมะพร้าวต่อลูก (ค่าคนขึ้น+ซื้อ+ขน)</th><td class="amount-cell"><?= number_format($learnedCosts['coconut_per_unit'], 2) ?> บาท/ลูก</td></tr>
                    <tr><th>ค่าปลอกต่อลูก</th><td class="amount-cell"><?= number_format($learnedCosts['peeling_per_unit'], 2) ?> บาท/ลูก</td></tr>
                    <tr><th>ค่าน้ำแข็ง+น้ำมันเฉลี่ยต่อสัปดาห์ทำงาน</th><td class="amount-cell"><?= number_format($learnedCosts['ice_fuel_per_week'], 2) ?> บาท/สัปดาห์</td></tr>
                    <tr>
                        <th>ค่าถุงต่อใบ</th>
                        <td class="amount-cell">
                            <?= $bagPackAmount !== null
                                ? number_format($learnedCosts['bag_per_unit'], 2) . ' บาท/ใบ (จากแพ็คล่าสุด ' . number_format($bagPackAmount, 2) . ' บาท/' . SIM_WATER_BAG_PACK_SIZE . ' ใบ)'
                                : 'ไม่มีข้อมูลราคาถุงน้ำ' ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <section class="card" data-reveal>
        <h2 class="section-title">วิธีคิดและข้อจำกัด</h2>
        <p class="goal-seeking-note">
            ระบบเรียนรู้อัตราผลผลิตจากข้อมูลย้อนหลังด้วย 2 วิธี: (1) ถุงน้ำและเนื้อขาว ใช้ linear regression
            (least squares) เทียบกับจำนวนที่เฉาะของแต่ละสัปดาห์ที่มีข้อมูลครบ เพื่อให้เห็นทั้งแนวโน้มคงที่
            (intercept) และอัตราต่อลูกเพิ่ม (slope) (2) กะลา/ผิว/เนื้อแห้ง/เปลือก ใช้อัตราเฉลี่ยจากยอดสะสม
            ทั้งช่วงข้อมูล เพราะขายเป็นก้อนไม่ใช่ทุกสัปดาห์ ส่วนต้นทุนเรียนรู้จาก 8 สัปดาห์ทำงานล่าสุดเท่านั้น
            เพื่อให้สะท้อนราคา/อัตราปัจจุบันมากกว่าค่าเฉลี่ยทั้งช่วง
        </p>
        <p class="goal-seeking-note">
            อัตราที่ได้ขึ้นอยู่กับข้อมูลที่บันทึกไว้ทั้งหมด ถ้าข้อมูลน้อยหรือมีความแปรปรวนสูง ค่าที่ได้
            (โดยเฉพาะ R&sup2; ต่ำ) จะแม่นยำน้อยลง ผลลัพธ์ทุกค่าในหน้านี้เป็นค่าประมาณสำหรับช่วยตัดสินใจ
            เท่านั้น ไม่ใช่การรับประกันผลที่จะเกิดขึ้นจริง
        </p>
        <p class="goal-seeking-note">
            การเทียบต่อลูก (ส่วน "ขายทั้งลูกหรือแปรรูป" และ "อยากได้กำไรเดือนละเท่าไร") ใช้อัตราเฉลี่ยต่อลูก
            ไม่ใช้ค่า b เพราะค่า b บอกการเปลี่ยนแปลงต่อการเฉาะเพิ่ม 1 ลูก และสูงเกินจริงเมื่อ intercept ติดลบ
        </p>
    </section>
</details>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
