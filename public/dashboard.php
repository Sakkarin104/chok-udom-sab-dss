<?php
/**
 * public/dashboard.php
 * ----------------------------------------------------------
 * สรุปกำไรขาดทุนรายเดือนเทียบกับเป้าหมาย
 * รายรับน้ำ+เนื้อขาวจะแยกตามสถานะยืนยัน และ pending จะไม่ถูกรวมในกำไรจริง
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/plan_service.php';

$pageTitle = 'ภาพรวม/เป้าหมาย';
$currentMonth = date('Y-m');

function isValidMonth(string $month): bool
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        return false;
    }

    [$year, $monthNumber] = array_map('intval', explode('-', $month));
    return checkdate($monthNumber, 1, $year);
}

$selectedMonth = $_GET['month'] ?? $currentMonth;
if (!isValidMonth($selectedMonth)) {
    $selectedMonth = $currentMonth;
}

$goalErrors = [];
$goalFormValue = '';
$successMessage = ($_GET['success'] ?? '') === 'goal' ? 'บันทึกเป้าหมายกำไรเรียบร้อยแล้ว' : null;

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="card"><p class="alert alert-error">เชื่อมต่อฐานข้อมูลไม่สำเร็จ: '
        . htmlspecialchars($e->getMessage()) . '</p></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form_type'] ?? '') === 'goal') {
    $postedMonth = trim($_POST['goal_month'] ?? '');
    $goalFormValue = trim($_POST['target_profit'] ?? '');
    $selectedMonth = isValidMonth($postedMonth) ? $postedMonth : $currentMonth;

    if (!isValidMonth($postedMonth)) {
        $goalErrors[] = 'เดือนเป้าหมายไม่ถูกต้อง';
    }

    if ($goalFormValue === '' || !is_numeric($goalFormValue) || (float) $goalFormValue < 0) {
        $goalErrors[] = 'เป้าหมายกำไรต้องเป็นตัวเลขไม่ติดลบ';
    }

    if (empty($goalErrors)) {
        try {
            $findGoal = $pdo->prepare('SELECT id FROM monthly_goals WHERE goal_month = ?');
            $findGoal->execute([$postedMonth]);
            $existingGoalId = $findGoal->fetchColumn();
            $targetProfit = (float) $goalFormValue;

            if ($existingGoalId !== false) {
                $updateGoal = $pdo->prepare(
                    'UPDATE monthly_goals SET target_profit = ? WHERE id = ?'
                );
                $updateGoal->execute([$targetProfit, $existingGoalId]);
            } else {
                $insertGoal = $pdo->prepare(
                    'INSERT INTO monthly_goals (goal_month, target_profit) VALUES (?, ?)'
                );
                $insertGoal->execute([$postedMonth, $targetProfit]);
            }

            header('Location: dashboard.php?month=' . urlencode($postedMonth) . '&success=goal');
            exit;
        } catch (PDOException $e) {
            $goalErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกเป้าหมาย: ' . $e->getMessage();
        }
    }
}

$monthStart = $selectedMonth . '-01';
$monthEnd = date('Y-m-d', strtotime($monthStart . ' +1 month'));

$goalStmt = $pdo->prepare('SELECT target_profit FROM monthly_goals WHERE goal_month = ?');
$goalStmt->execute([$selectedMonth]);
$goalRow = $goalStmt->fetch();
$targetProfit = $goalRow !== false ? (float) $goalRow['target_profit'] : null;
if ($goalFormValue === '' && $targetProfit !== null) {
    $goalFormValue = number_format($targetProfit, 2, '.', '');
}

$revenue = [
    'husk' => 0.0,
    'shell' => 0.0,
    'whole_coconut' => 0.0,
    'dried_meat_skin' => 0.0,
    'd_confirmed' => 0.0,
    'd_pending' => 0.0,
];

$huskStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(truck_count * price_per_truck), 0)
     FROM husk_sales WHERE sale_date >= ? AND sale_date < ?'
);
$huskStmt->execute([$monthStart, $monthEnd]);
$revenue['husk'] = (float) $huskStmt->fetchColumn();

$shellStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(weight_kg * price_per_kg), 0)
     FROM shell_sales WHERE sale_date >= ? AND sale_date < ?'
);
$shellStmt->execute([$monthStart, $monthEnd]);
$revenue['shell'] = (float) $shellStmt->fetchColumn();

$wholeCoconutStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(wcs.quantity * wcs.price_per_unit), 0)
     FROM whole_coconut_sales wcs
     JOIN production_days pd ON pd.id = wcs.production_day_id
     WHERE pd.work_date >= ? AND pd.work_date < ?'
);
$wholeCoconutStmt->execute([$monthStart, $monthEnd]);
$revenue['whole_coconut'] = (float) $wholeCoconutStmt->fetchColumn();

$driedMeatSkinStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(
        COALESCE(dried_meat_kg, 0) * COALESCE(dried_meat_price_per_kg, 0)
        + COALESCE(skin_kg, 0) * COALESCE(skin_price_per_kg, 0)
     ), 0)
     FROM dried_meat_skin_sales WHERE sale_date >= ? AND sale_date < ?'
);
$driedMeatSkinStmt->execute([$monthStart, $monthEnd]);
$revenue['dried_meat_skin'] = (float) $driedMeatSkinStmt->fetchColumn();

$settlementStmt = $pdo->prepare(
    'SELECT payment_status, COALESCE(SUM(COALESCE(water_revenue, 0) + COALESCE(meat_revenue, 0)), 0) AS total
     FROM weekly_settlements
     WHERE payment_status IN (?, ?) AND week_start_date >= ? AND week_start_date < ?
     GROUP BY payment_status'
);
$settlementStmt->execute(['confirmed', 'pending', $monthStart, $monthEnd]);
foreach ($settlementStmt->fetchAll() as $row) {
    $revenue[$row['payment_status'] === 'confirmed' ? 'd_confirmed' : 'd_pending'] = (float) $row['total'];
}

$expenseTotals = [
    'garden_deliveries' => 0.0,
    'peeling' => 0.0,
    'miscellaneous' => 0.0,
];

$gardenDeliveryStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(
        COALESCE(tree_count, 0) * tree_labor_rate
        + COALESCE(coconut_count, 0) * (coconut_price_rate + coconut_carry_rate)
     ), 0)
     FROM garden_deliveries WHERE delivery_date >= ? AND delivery_date < ?'
);
$gardenDeliveryStmt->execute([$monthStart, $monthEnd]);
$expenseTotals['garden_deliveries'] = (float) $gardenDeliveryStmt->fetchColumn();

$peelingStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(pl.coconuts_peeled * pl.wage_rate_per_coconut), 0)
     FROM peeling_logs pl
     JOIN production_days pd ON pd.id = pl.production_day_id
     WHERE pd.work_date >= ? AND pd.work_date < ?'
);
$peelingStmt->execute([$monthStart, $monthEnd]);
$expenseTotals['peeling'] = (float) $peelingStmt->fetchColumn();

$expenseByCategoryStmt = $pdo->prepare(
    'SELECT category, COALESCE(SUM(amount), 0) AS total
     FROM expenses WHERE expense_date >= ? AND expense_date < ?
     GROUP BY category'
);
$expenseByCategoryStmt->execute([$monthStart, $monthEnd]);
$expenseByCategory = [];
foreach ($expenseByCategoryStmt->fetchAll() as $row) {
    $expenseByCategory[$row['category']] = (float) $row['total'];
    $expenseTotals['miscellaneous'] += (float) $row['total'];
}

$categoryLabels = [
    'fuel' => 'น้ำมัน',
    'ice' => 'น้ำแข็ง',
    'bag' => 'ถุงน้ำ',
    'other' => 'อื่นๆ',
];
$confirmedRevenue = $revenue['husk'] + $revenue['shell'] + $revenue['whole_coconut']
    + $revenue['dried_meat_skin'] + $revenue['d_confirmed'];
$pendingRevenue = $revenue['d_pending'];
$totalExpenses = array_sum($expenseTotals);
$actualProfit = $confirmedRevenue - $totalExpenses;
$estimatedProfit = $actualProfit + $pendingRevenue;
$progressPercent = $targetProfit !== null && $targetProfit > 0
    ? ($actualProfit / $targetProfit) * 100
    : 0;
$progressWidth = min(max($progressPercent, 0), 100);
$progressClass = $progressPercent >= 100 ? 'progress-complete'
    : ($progressPercent >= 50 ? 'progress-half' : 'progress-low');

$revenueChartItems = [
    ['label' => 'เปลือก', 'value' => $revenue['husk']],
    ['label' => 'กะลา', 'value' => $revenue['shell']],
    ['label' => 'มะพร้าวทั้งลูก', 'value' => $revenue['whole_coconut']],
    ['label' => 'เนื้อแห้ง+ผิว', 'value' => $revenue['dried_meat_skin']],
    ['label' => 'น้ำ+เนื้อขาว (ยืนยันแล้ว)', 'value' => $revenue['d_confirmed']],
];
$revenueChartItems = array_values(array_filter($revenueChartItems, function (array $item): bool {
    return $item['value'] > 0;
}));
$revenueChartMax = !empty($revenueChartItems)
    ? max(array_column($revenueChartItems, 'value'))
    : 0;
foreach ($revenueChartItems as &$chartItem) {
    $chartItem['percent'] = $revenueChartMax > 0 ? ($chartItem['value'] / $revenueChartMax) * 100 : 0;
}
unset($chartItem);

$profitTrend = [];
$profitTrendStmt = $pdo->prepare(
    'SELECT
        (SELECT target_profit FROM monthly_goals WHERE goal_month = ?) AS target_profit,
        COALESCE((SELECT SUM(truck_count * price_per_truck) FROM husk_sales WHERE sale_date >= ? AND sale_date < ?), 0)
        + COALESCE((SELECT SUM(weight_kg * price_per_kg) FROM shell_sales WHERE sale_date >= ? AND sale_date < ?), 0)
        + COALESCE((SELECT SUM(wcs.quantity * wcs.price_per_unit) FROM whole_coconut_sales wcs JOIN production_days pd ON pd.id = wcs.production_day_id WHERE pd.work_date >= ? AND pd.work_date < ?), 0)
        + COALESCE((SELECT SUM(COALESCE(dried_meat_kg, 0) * COALESCE(dried_meat_price_per_kg, 0) + COALESCE(skin_kg, 0) * COALESCE(skin_price_per_kg, 0)) FROM dried_meat_skin_sales WHERE sale_date >= ? AND sale_date < ?), 0)
        + COALESCE((SELECT SUM(COALESCE(water_revenue, 0) + COALESCE(meat_revenue, 0)) FROM weekly_settlements WHERE payment_status = \'confirmed\' AND week_start_date >= ? AND week_start_date < ?), 0)
        - COALESCE((SELECT SUM(COALESCE(tree_count, 0) * tree_labor_rate + COALESCE(coconut_count, 0) * (coconut_price_rate + coconut_carry_rate)) FROM garden_deliveries WHERE delivery_date >= ? AND delivery_date < ?), 0)
        - COALESCE((SELECT SUM(pl.coconuts_peeled * pl.wage_rate_per_coconut) FROM peeling_logs pl JOIN production_days pd ON pd.id = pl.production_day_id WHERE pd.work_date >= ? AND pd.work_date < ?), 0)
        - COALESCE((SELECT SUM(amount) FROM expenses WHERE expense_date >= ? AND expense_date < ?), 0) AS actual_profit'
);
for ($trendOffset = 5; $trendOffset >= 0; $trendOffset--) {
    $trendMonthStart = date('Y-m-01', strtotime($monthStart . ' -' . $trendOffset . ' months'));
    $trendMonth = date('Y-m', strtotime($trendMonthStart));
    $trendMonthEnd = date('Y-m-d', strtotime($trendMonthStart . ' +1 month'));
    $trendParams = [$trendMonth];
    for ($trendParam = 0; $trendParam < 8; $trendParam++) {
        $trendParams[] = $trendMonthStart;
        $trendParams[] = $trendMonthEnd;
    }
    $profitTrendStmt->execute($trendParams);
    $trendRow = $profitTrendStmt->fetch();
    $profitTrend[] = [
        'label' => date('m/y', strtotime($trendMonthStart)),
        // เก็บค่าจริงทั้งบวกและลบ ไม่ตัดกำไรติดลบให้เป็น 0 (ต่างจากเดิม)
        'actual' => (float) ($trendRow['actual_profit'] ?? 0),
        // target_profit เป็น NULL ถ้าเดือนนั้นไม่ได้ตั้งเป้าไว้ — ใช้แยกว่าจะวาดแท่งเป้าหมายหรือไม่
        'target' => $trendRow['target_profit'] !== null ? (float) $trendRow['target_profit'] : null,
    ];
}

// สเกลเดียวกันทั้งกราฟ: แกน "เหนือเส้นฐาน" (กำไร+เป้าหมาย) สูงคงที่ 175px เท่ากับ
// สเกลของกราฟแนวตั้งอื่นในระบบ ส่วนแกน "ใต้เส้นฐาน" (ขาดทุน) สูงไม่คงที่ — คำนวณ
// เป็นสัดส่วนของแกนเหนือเส้นฐานตามอัตราส่วน (ขาดทุนมากสุด/ค่ามากสุดทั้งกราฟ) ทำให้
// 1 บาท มีความสูงเท่ากันทั้งสองฝั่ง และถ้าไม่มีเดือนใดขาดทุนเลยจะได้ความสูง 0 (ไม่เผื่อพื้นที่)
const PROFIT_TREND_ABOVE_BOX_PX = 175.0;
$profitTrendAboveValues = [];
$profitTrendBelowMagnitudes = [];
foreach ($profitTrend as $trendItem) {
    if ($trendItem['actual'] >= 0) {
        $profitTrendAboveValues[] = $trendItem['actual'];
    } else {
        $profitTrendBelowMagnitudes[] = abs($trendItem['actual']);
    }
    if ($trendItem['target'] !== null) {
        $profitTrendAboveValues[] = $trendItem['target'];
    }
}
$profitTrendAboveMax = !empty($profitTrendAboveValues) ? max($profitTrendAboveValues) : 0;
$profitTrendBelowMax = !empty($profitTrendBelowMagnitudes) ? max($profitTrendBelowMagnitudes) : 0;
$profitTrendGlobalMax = max($profitTrendAboveMax, $profitTrendBelowMax);

$profitTrendBelowBoxPx = $profitTrendGlobalMax > 0
    ? PROFIT_TREND_ABOVE_BOX_PX * ($profitTrendBelowMax / $profitTrendGlobalMax)
    : 0.0;

foreach ($profitTrend as &$trendItem) {
    $trendItem['profitBarPercent'] = ($profitTrendGlobalMax > 0 && $trendItem['actual'] >= 0)
        ? ($trendItem['actual'] / $profitTrendGlobalMax) * 100
        : 0;
    $trendItem['targetBarPercent'] = ($profitTrendGlobalMax > 0 && $trendItem['target'] !== null)
        ? ($trendItem['target'] / $profitTrendGlobalMax) * 100
        : 0;
    $trendItem['lossBarPercent'] = ($profitTrendBelowMax > 0 && $trendItem['actual'] < 0)
        ? (abs($trendItem['actual']) / $profitTrendBelowMax) * 100
        : 0;
}
unset($trendItem);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-heading" data-reveal>
    <div>
        <h1 class="section-title">ภาพรวมกำไรขาดทุนรายเดือน</h1>
        <p class="form-hint">เดือน <?= htmlspecialchars($selectedMonth) ?> · รายรับน้ำ+เนื้อขาวที่ยังไม่ยืนยันจะไม่รวมในกำไรจริง</p>
    </div>
</div>

<div class="card dashboard-controls" data-reveal>
    <div class="dashboard-control-grid">
        <form method="get" action="dashboard.php">
            <div class="form-group">
                <label for="month">เดือนที่ดู</label>
                <input type="month" id="month" name="month" value="<?= htmlspecialchars($selectedMonth) ?>" required>
            </div>
            <button type="submit" class="btn btn-secondary">ดูเดือนนี้</button>
        </form>

        <form method="post" action="dashboard.php">
            <input type="hidden" name="form_type" value="goal">
            <input type="hidden" name="goal_month" value="<?= htmlspecialchars($selectedMonth) ?>">
            <div class="form-group">
                <label for="target_profit">เป้าหมายกำไรเดือนนี้ (บาท)</label>
                <input type="number" id="target_profit" name="target_profit" min="0" step="0.01"
                       value="<?= htmlspecialchars($goalFormValue) ?>" required>
            </div>
            <button type="submit" class="btn btn-primary">บันทึกเป้าหมาย</button>
        </form>
    </div>
    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>
    <?php if (!empty($goalErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($goalErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>

<div class="dashboard-columns">
    <section class="card" data-reveal>
        <h2 class="section-title">รายรับเดือนนี้</h2>
        <table>
            <tbody>
                <tr><th>เปลือก</th><td class="amount-cell"><?= number_format($revenue['husk'], 2) ?> บาท</td></tr>
                <tr><th>กะลา</th><td class="amount-cell"><?= number_format($revenue['shell'], 2) ?> บาท</td></tr>
                <tr><th>มะพร้าวทั้งลูก</th><td class="amount-cell"><?= number_format($revenue['whole_coconut'], 2) ?> บาท</td></tr>
                <tr><th>เนื้อแห้ง+ผิว</th><td class="amount-cell"><?= number_format($revenue['dried_meat_skin'], 2) ?> บาท</td></tr>
                <tr><th>น้ำ+เนื้อขาว (ยืนยันแล้ว)</th><td class="amount-cell"><?= number_format($revenue['d_confirmed'], 2) ?> บาท</td></tr>
                <tr class="table-total"><th>ยอดรวมรายรับจริง</th><td class="amount-cell"><span class="js-count-up" data-count-up="<?= htmlspecialchars(number_format($confirmedRevenue, 2, '.', '')) ?>"><?= number_format($confirmedRevenue, 2) ?></span> บาท</td></tr>
            </tbody>
        </table>
        <?php if (!empty($revenueChartItems)): ?>
            <div class="chart-wrap chart-wrap--horizontal" data-reveal>
                <h3 class="chart-title">รายรับแยกตามประเภท (เดือนนี้)</h3>
                <?php foreach ($revenueChartItems as $chartItem): ?>
                    <div class="chart-row">
                        <span class="chart-row__label"><?= htmlspecialchars($chartItem['label']) ?></span>
                        <span class="chart-bar-bg"><span class="chart-bar-fill" style="width: <?= number_format($chartItem['percent'], 2, '.', '') ?>%"></span></span>
                        <strong class="chart-row__value"><?= number_format($chartItem['value'], 2) ?> บาท</strong>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p class="pending-note">น้ำ+เนื้อขาว (รอยืนยัน): <?= number_format($pendingRevenue, 2) ?> บาท</p>
    </section>

    <section class="card" data-reveal>
        <h2 class="section-title">รายจ่ายเดือนนี้</h2>
        <table>
            <tbody>
                <tr><th>ค่าแรงคนขึ้น + ค่าซื้อจากสวน</th><td class="amount-cell"><?= number_format($expenseTotals['garden_deliveries'], 2) ?> บาท</td></tr>
                <tr><th>ค่าแรงคนปลอก</th><td class="amount-cell"><?= number_format($expenseTotals['peeling'], 2) ?> บาท</td></tr>
                <tr><th>ค่าใช้จ่ายเบ็ดเตล็ด</th><td class="amount-cell"><?= number_format($expenseTotals['miscellaneous'], 2) ?> บาท</td></tr>
                <?php foreach ($categoryLabels as $category => $label): ?>
                    <tr class="expense-detail"><td><?= htmlspecialchars($label) ?></td><td class="amount-cell"><?= number_format($expenseByCategory[$category] ?? 0, 2) ?> บาท</td></tr>
                <?php endforeach; ?>
                <tr class="table-total"><th>ยอดรวมรายจ่าย</th><td class="amount-cell"><span class="js-count-up" data-count-up="<?= htmlspecialchars(number_format($totalExpenses, 2, '.', '')) ?>"><?= number_format($totalExpenses, 2) ?></span> บาท</td></tr>
            </tbody>
        </table>
    </section>
</div>

<section class="profit-card <?= $actualProfit >= 0 ? 'profit-positive' : 'profit-negative' ?>" data-reveal>
    <p class="profit-card__eyebrow">ผลลัพธ์เดือน <?= htmlspecialchars($selectedMonth) ?></p>
    <h2>กำไรจริง</h2>
    <p class="profit-card__amount"><span class="js-count-up" data-count-up="<?= htmlspecialchars(number_format($actualProfit, 2, '.', '')) ?>"><?= number_format($actualProfit, 2) ?></span> <span>บาท</span></p>
    <p class="estimated-profit">กำไรประมาณการ <?= number_format($estimatedProfit, 2) ?> บาท <span>(รวมยอดที่ยังไม่ยืนยัน)</span></p>

    <div class="goal-summary">
        <div>
            <span class="goal-summary__label">เป้าหมายเดือนนี้</span>
            <strong><?= $targetProfit !== null ? number_format($targetProfit, 2) . ' บาท' : 'ยังไม่ได้ตั้งเป้าหมายเดือนนี้' ?></strong>
        </div>
        <div class="goal-summary__percent">
            <span class="goal-summary__label">ความคืบหน้า</span>
            <strong><?= $targetProfit !== null ? number_format($progressPercent, 2) . '%' : '-' ?></strong>
        </div>
    </div>
    <?php if ($targetProfit !== null): ?>
        <div class="progress-track" role="progressbar" aria-valuenow="<?= htmlspecialchars(number_format($progressPercent, 2, '.', '')) ?>" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar <?= $progressClass ?>" style="width: <?= htmlspecialchars(number_format($progressWidth, 2, '.', '')) ?>%"></div>
        </div>
    <?php endif; ?>
</section>

<section class="card goal-seeking-card" data-reveal>
    <h2 class="section-title">จะถึงเป้าได้อย่างไร</h2>
    <?php if ($targetProfit === null): ?>
        <p class="goal-seeking-status">ยังไม่ได้ตั้งเป้าหมายเดือนนี้</p>
    <?php elseif ($selectedMonth < $currentMonth): ?>
        <?php if ($actualProfit >= $targetProfit): ?>
            <p class="goal-seeking-status">เดือนนี้ถึงเป้าแล้ว</p>
        <?php else: ?>
            <p class="goal-shortfall">
                เดือนนี้ไม่ถึงเป้า ขาดไป <strong><?= number_format($targetProfit - $actualProfit, 2) ?> บาท</strong>
            </p>
        <?php endif; ?>
    <?php else: ?>
        <?php
        // เดือนปัจจุบันหรือเดือนข้างหน้า — คำนวณผ่าน includes/plan_service.php
        // (buildGoalPlan()) จุดเดียวกับที่โหมด "อยากได้กำไรเดือนละเท่าไร" ของ
        // production-simulator.php ใช้ เพื่อให้ตัวเลขตรงกันทั้งสองหน้าเสมอ
        $monthlyPlan = buildGoalPlan($pdo, $selectedMonth, $targetProfit);
        $monthlyPlanResult = $monthlyPlan['result'];
        $monthlyPlanAlternatives = $monthlyPlan['alternatives'];
        ?>
        <?php if (!$monthlyPlan['has_sufficient_data']): ?>
            <p class="goal-seeking-status">
                ข้อมูลยังไม่พอสำหรับคำนวณแผน (มีสัปดาห์ที่ใช้ได้ <?= $monthlyPlan['week_count'] ?> สัปดาห์
                ต้องการอย่างน้อย <?= $monthlyPlan['min_weeks_required'] ?> สัปดาห์)
            </p>
        <?php else: ?>
            <?php
            $monthlyPlanPerWeek = $monthlyPlan['plan_weeks'] > 0
                ? $monthlyPlanResult['required_n_month'] / $monthlyPlan['plan_weeks']
                : 0.0;
            ?>
            <div class="summary-box<?= $monthlyPlanResult['feasible'] ? '' : ' summary-box--negative' ?>" data-reveal>
                <?php if ($monthlyPlanResult['feasible']): ?>
                    <p>ถ้าอยากได้กำไร <strong><?= number_format($targetProfit, 2) ?> บาท</strong> ต้องใช้มะพร้าวประมาณ
                        <strong><?= number_format($monthlyPlanResult['required_n_month'], 0) ?> ลูก</strong>
                        (สัปดาห์ละ <?= number_format($monthlyPlanPerWeek, 0) ?> ลูก)</p>
                <?php else: ?>
                    <p>เป้า <strong><?= number_format($targetProfit, 2) ?> บาท</strong> ทำไม่ได้ที่ราคานี้
                        ได้สูงสุดประมาณ <strong><?= number_format($monthlyPlanResult['max_achievable_profit'], 2) ?> บาท</strong></p>
                    <p>
                        <?php if ($monthlyPlanAlternatives['required_meat_price'] !== null): ?>
                            ถ้าอยากถึงเป้า ราคาเนื้อขาวต้องถึงประมาณ <strong><?= number_format($monthlyPlanAlternatives['required_meat_price'], 2) ?> บาท/กก.</strong>
                        <?php else: ?>
                            ไม่สามารถประมาณราคาเนื้อขาวที่ต้องใช้ได้จากข้อมูลปัจจุบัน
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="stat-grid" data-reveal>
                <div class="stat-card">
                    <p class="stat-card__label">มะพร้าวที่ต้องใช้ต่อสัปดาห์</p>
                    <p class="stat-card__value"><?= number_format($monthlyPlanPerWeek, 0) ?> <span>ลูก</span></p>
                </div>
                <div class="stat-card<?= $monthlyPlanResult['feasible'] ? '' : ' stat-card--negative' ?>">
                    <p class="stat-card__label"><?= $monthlyPlanResult['feasible'] ? 'กำไรที่คาด' : 'กำไรสูงสุดที่ทำได้' ?></p>
                    <p class="stat-card__value">
                        <?= number_format($monthlyPlanResult['feasible'] ? $monthlyPlanResult['profit'] : $monthlyPlanResult['max_achievable_profit'], 2) ?>
                        <span>บาท</span>
                    </p>
                </div>
            </div>

            <p>
                <a href="production-simulator.php?mode=goal&plan_month=<?= urlencode($selectedMonth) ?>&plan_target=<?= urlencode(number_format($targetProfit, 2, '.', '')) ?>#plan" class="btn btn-secondary">
                    ดูว่าต้องใช้อะไรเท่าไร
                </a>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="card chart-card" data-reveal>
    <h2 class="section-title">แนวโน้มกำไรเทียบเป้าหมาย</h2>
    <div class="profit-trend-legend">
        <span class="profit-trend-legend__item profit-trend-legend__item--profit">กำไร</span>
        <span class="profit-trend-legend__item profit-trend-legend__item--loss">ขาดทุน</span>
        <span class="profit-trend-legend__item profit-trend-legend__item--target">เป้าหมาย</span>
    </div>
    <div class="profit-trend">
        <?php foreach ($profitTrend as $trendItem): ?>
            <div class="profit-trend__column">
                <div class="profit-trend__above">
                    <?php if ($trendItem['target'] !== null): ?>
                        <span class="profit-trend__bar profit-trend__bar--target" style="height: <?= number_format($trendItem['targetBarPercent'], 2, '.', '') ?>%"></span>
                    <?php endif; ?>
                    <?php if ($trendItem['actual'] >= 0): ?>
                        <span class="profit-trend__bar profit-trend__bar--profit" style="height: <?= number_format($trendItem['profitBarPercent'], 2, '.', '') ?>%"></span>
                    <?php endif; ?>
                </div>
                <div class="profit-trend__baseline"></div>
                <div class="profit-trend__below" style="height: <?= number_format($profitTrendBelowBoxPx, 2, '.', '') ?>px">
                    <?php if ($trendItem['actual'] < 0): ?>
                        <span class="profit-trend__bar profit-trend__bar--loss" style="height: <?= number_format($trendItem['lossBarPercent'], 2, '.', '') ?>%"></span>
                    <?php endif; ?>
                </div>
                <span class="profit-trend__label"><?= htmlspecialchars($trendItem['label']) ?></span>
                <span class="profit-trend__value"><?= number_format($trendItem['actual'], 0) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
