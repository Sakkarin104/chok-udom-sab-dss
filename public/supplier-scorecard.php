<?php
/**
 * public/supplier-scorecard.php
 * ----------------------------------------------------------
 * หน้าเทียบคุณภาพและต้นทุนของแต่ละสวน
 * ข้อมูล delivery กรองตามช่วงวันที่ ส่วนข้อมูลสวนเป็น master data
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'เทียบคุณภาพสวน';
$today = date('Y-m-d');
$defaultStartDate = date('Y-m-d', strtotime('-3 months'));

function isValidDate(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year);
}

$selectedStartDate = $_GET['start_date'] ?? $defaultStartDate;
$selectedEndDate = $_GET['end_date'] ?? $today;
$dateErrors = [];

if (!isValidDate($selectedStartDate)) {
    $dateErrors[] = 'วันเริ่มต้นไม่ถูกต้อง';
    $selectedStartDate = $defaultStartDate;
}
if (!isValidDate($selectedEndDate)) {
    $dateErrors[] = 'วันสิ้นสุดไม่ถูกต้อง';
    $selectedEndDate = $today;
}
if ($selectedStartDate > $selectedEndDate) {
    $dateErrors[] = 'วันเริ่มต้นต้องไม่เกินวันสิ้นสุด';
    $selectedStartDate = $defaultStartDate;
    $selectedEndDate = $today;
}

$scorecards = [];

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="card"><p class="alert alert-error">เชื่อมต่อฐานข้อมูลไม่สำเร็จ: '
        . htmlspecialchars($e->getMessage()) . '</p></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$scorecardStmt = $pdo->prepare(
    'SELECT
        g.id,
        g.name,
        g.avg_daily_yield_normal,
        g.avg_daily_yield_low,
        g.expected_defect_rate,
        aliases.alias_names,
        COALESCE(deliveries.delivery_count, 0) AS delivery_count,
        COALESCE(deliveries.total_tree_count, 0) AS total_tree_count,
        COALESCE(deliveries.total_coconut_count, 0) AS total_coconut_count,
        COALESCE(deliveries.total_cost, 0) AS total_cost
     FROM gardens g
     LEFT JOIN (
        SELECT
            garden_id,
            GROUP_CONCAT(alias_name ORDER BY alias_name SEPARATOR \', \') AS alias_names
        FROM garden_aliases
        GROUP BY garden_id
     ) aliases ON aliases.garden_id = g.id
     LEFT JOIN (
        SELECT
            garden_id,
            COUNT(*) AS delivery_count,
            COALESCE(SUM(COALESCE(tree_count, 0)), 0) AS total_tree_count,
            COALESCE(SUM(COALESCE(coconut_count, 0)), 0) AS total_coconut_count,
            COALESCE(SUM(
                COALESCE(tree_count, 0) * tree_labor_rate
                + COALESCE(coconut_count, 0) * (coconut_price_rate + coconut_carry_rate)
            ), 0) AS total_cost
        FROM garden_deliveries
        WHERE delivery_date >= ? AND delivery_date <= ?
        GROUP BY garden_id
     ) deliveries ON deliveries.garden_id = g.id
     ORDER BY g.name ASC'
);
$scorecardStmt->execute([$selectedStartDate, $selectedEndDate]);

foreach ($scorecardStmt->fetchAll() as $row) {
    $totalCoconutCount = (float) $row['total_coconut_count'];
    $totalCost = (float) $row['total_cost'];
    $expectedDefectRate = $row['expected_defect_rate'] !== null
        ? (float) $row['expected_defect_rate']
        : null;
    $averageCostPerCoconut = $totalCoconutCount > 0
        ? $totalCost / $totalCoconutCount
        : null;
    $goodYieldFactor = $expectedDefectRate !== null
        ? 1 - ($expectedDefectRate / 100)
        : null;
    $averageCostPerGoodCoconut = $averageCostPerCoconut !== null
        && $goodYieldFactor !== null && $goodYieldFactor > 0
        ? $averageCostPerCoconut / $goodYieldFactor
        : null;

    $scorecards[] = [
        'id' => (int) $row['id'],
        'name' => $row['name'],
        'alias_names' => $row['alias_names'],
        'delivery_count' => (int) $row['delivery_count'],
        'total_tree_count' => (float) $row['total_tree_count'],
        'total_coconut_count' => $totalCoconutCount,
        'total_cost' => $totalCost,
        'average_cost_per_coconut' => $averageCostPerCoconut,
        'expected_defect_rate' => $expectedDefectRate,
        'average_cost_per_good_coconut' => $averageCostPerGoodCoconut,
        'avg_daily_yield_normal' => $row['avg_daily_yield_normal'] !== null
            ? (float) $row['avg_daily_yield_normal']
            : null,
        'avg_daily_yield_low' => $row['avg_daily_yield_low'] !== null
            ? (float) $row['avg_daily_yield_low']
            : null,
    ];
}

usort($scorecards, function (array $first, array $second): int {
    $firstCost = $first['average_cost_per_good_coconut'];
    $secondCost = $second['average_cost_per_good_coconut'];

    if ($firstCost === null && $secondCost === null) {
        return strcasecmp($first['name'], $second['name']);
    }
    if ($firstCost === null) {
        return 1;
    }
    if ($secondCost === null) {
        return -1;
    }
    if ($firstCost === $secondCost) {
        return strcasecmp($first['name'], $second['name']);
    }

    return $firstCost <=> $secondCost;
});

$rank = 0;
foreach ($scorecards as &$scorecard) {
    if ($scorecard['average_cost_per_good_coconut'] !== null) {
        $rank++;
        $scorecard['value_rank'] = $rank <= 3 ? $rank : null;
    } else {
        $scorecard['value_rank'] = null;
    }
}
unset($scorecard);

$supplierChart = array_slice(array_values(array_filter($scorecards, function (array $scorecard): bool {
    return $scorecard['average_cost_per_good_coconut'] !== null;
})), 0, 10);
$supplierChartMax = !empty($supplierChart)
    ? max(array_column($supplierChart, 'average_cost_per_good_coconut'))
    : 0;
foreach ($supplierChart as &$supplierChartItem) {
    $supplierChartItem['percent'] = $supplierChartMax > 0
        ? ($supplierChartItem['average_cost_per_good_coconut'] / $supplierChartMax) * 100
        : 0;
}
unset($supplierChartItem);

// กราฟอัตราของเสียโดยประมาณ: master data จากตาราง gardens ตรงๆ ไม่ผูกกับช่วงวันที่
$defectChart = [];
$defectStmt = $pdo->query(
    'SELECT name, expected_defect_rate
     FROM gardens
     WHERE expected_defect_rate IS NOT NULL
     ORDER BY expected_defect_rate ASC, name ASC'
);
foreach ($defectStmt->fetchAll() as $row) {
    $defectChart[] = [
        'name' => $row['name'],
        'rate' => (float) $row['expected_defect_rate'],
    ];
}
$defectChartMax = !empty($defectChart) ? max(array_column($defectChart, 'rate')) : 0;
foreach ($defectChart as $defectIndex => &$defectChartItem) {
    $defectChartItem['percent'] = $defectChartMax > 0
        ? ($defectChartItem['rate'] / $defectChartMax) * 100
        : 0;
    $defectChartItem['is_best'] = $defectIndex < 3;
}
unset($defectChartItem);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card" data-reveal>
    <h1 class="section-title">เทียบคุณภาพ/ต้นทุนของแต่ละสวน</h1>
    <p class="form-hint">เปรียบเทียบต้นทุนจากข้อมูลการรับมะพร้าวในช่วงวันที่เลือก โดยข้อมูลผลผลิตและอัตราของเสียเป็นข้อมูลประจำสวน</p>

    <?php if (!empty($dateErrors)): ?>
        <div class="alert alert-error">
            กรุณาตรวจสอบช่วงวันที่
            <ul>
                <?php foreach ($dateErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="get" action="supplier-scorecard.php" class="date-picker-form">
        <div class="form-group">
            <label for="start_date">วันเริ่มต้น</label>
            <input type="date" id="start_date" name="start_date"
                   value="<?= htmlspecialchars($selectedStartDate) ?>" required>
        </div>
        <div class="form-group">
            <label for="end_date">วันสิ้นสุด</label>
            <input type="date" id="end_date" name="end_date"
                   value="<?= htmlspecialchars($selectedEndDate) ?>" required>
        </div>
        <button type="submit" class="btn btn-secondary">ดูช่วงเวลานี้</button>
    </form>
</div>

<div class="card supplier-scorecard-card" data-reveal>
    <h2 class="section-title">
        สรุปทุกสวน
        <span class="badge-count"><?= count($scorecards) ?> สวน</span>
    </h2>
    <?php if (empty($scorecards)): ?>
        <p>ยังไม่มีข้อมูลสวนในระบบ</p>
    <?php else: ?>
        <div class="supplier-scorecard-table-wrap">
            <table class="supplier-scorecard-table">
                <thead>
                    <tr>
                        <th>ชื่อสวน / ชื่อเรียกอื่น</th>
                        <th>รับกี่ครั้ง</th>
                        <th>รวมต้น</th>
                        <th>รวมลูก</th>
                        <th>ต้นทุนรวม</th>
                        <th>ต้นทุนเฉลี่ย/ลูก</th>
                        <th>ของเสียโดยประมาณ</th>
                        <th>ต้นทุนเฉลี่ย/ลูกดี</th>
                        <th>ผลผลิตเฉลี่ย/วัน<br>ดก / ขาดคอ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($scorecards as $scorecard): ?>
                        <tr class="<?= $scorecard['value_rank'] !== null ? 'supplier-value-row' : '' ?>">
                            <td>
                                <strong><?= htmlspecialchars($scorecard['name']) ?></strong>
                                <?php if ($scorecard['alias_names'] !== null && $scorecard['alias_names'] !== ''): ?>
                                    <br><span class="supplier-aliases"><?= htmlspecialchars($scorecard['alias_names']) ?></span>
                                <?php endif; ?>
                                <?php if ($scorecard['value_rank'] !== null): ?>
                                    <span class="supplier-value-badge">คุ้มค่าที่สุด</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $scorecard['delivery_count'] > 0 ? number_format($scorecard['delivery_count']) : '0' ?></td>
                            <td><?= $scorecard['delivery_count'] > 0 ? number_format($scorecard['total_tree_count'], 2) : '0' ?></td>
                            <td><?= $scorecard['delivery_count'] > 0 ? number_format($scorecard['total_coconut_count'], 2) : '0' ?></td>
                            <td><?= $scorecard['delivery_count'] > 0 ? number_format($scorecard['total_cost'], 2) . ' บาท' : '-' ?></td>
                            <td><?= $scorecard['average_cost_per_coconut'] !== null ? number_format($scorecard['average_cost_per_coconut'], 2) . ' บาท' : '-' ?></td>
                            <td><?= $scorecard['expected_defect_rate'] !== null ? number_format($scorecard['expected_defect_rate'], 2) . '%' : '-' ?></td>
                            <td><?= $scorecard['average_cost_per_good_coconut'] !== null ? number_format($scorecard['average_cost_per_good_coconut'], 2) . ' บาท' : '-' ?></td>
                            <td>
                                <?= $scorecard['avg_daily_yield_normal'] !== null ? number_format($scorecard['avg_daily_yield_normal'], 1) : '-' ?>
                                /
                                <?= $scorecard['avg_daily_yield_low'] !== null ? number_format($scorecard['avg_daily_yield_low'], 1) : '-' ?> ลูก
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <p class="supplier-scorecard-note">
        ต้นทุนเฉลี่ย/ลูกดี = ต้นทุนเฉลี่ย/ลูก ÷ (1 - อัตราของเสียโดยประมาณ/100)
        โดยอัตราของเสียเป็นค่าประมาณที่สวนแจ้งไว้ อาจไม่ตรงกับความจริงเป๊ะทุกครั้ง
    </p>
</div>

<?php if (!empty($defectChart)): ?>
<div class="card chart-card" data-reveal>
    <h2 class="section-title">เทียบอัตราของเสียโดยประมาณระหว่างสวน</h2>
    <div class="chart-wrap chart-wrap--horizontal">
        <?php foreach ($defectChart as $defectChartItem): ?>
            <div class="chart-row">
                <span class="chart-row__label"><?= htmlspecialchars($defectChartItem['name']) ?></span>
                <span class="chart-bar-bg"><span class="chart-bar-fill<?= $defectChartItem['is_best'] ? ' chart-bar-fill--best' : '' ?>" style="width: <?= number_format($defectChartItem['percent'], 2, '.', '') ?>%"></span></span>
                <strong class="chart-row__value"><?= number_format($defectChartItem['rate'], 2) ?>%</strong>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="supplier-scorecard-note">แท่งสีเขียว = 3 สวนที่มีของเสียโดยประมาณน้อยที่สุด (ข้อมูลประจำสวน ไม่ขึ้นกับช่วงวันที่ที่เลือก)</p>
</div>
<?php else: ?>
<p class="supplier-scorecard-note">ยังไม่มีข้อมูลอัตราของเสีย <a href="gardens.php">ไปเพิ่มได้ที่หน้าจัดการสวน</a></p>
<?php endif; ?>

<?php if (!empty($supplierChart)): ?>
<div class="card chart-card" data-reveal>
    <h2 class="section-title">เทียบต้นทุนเฉลี่ย/ลูกดีระหว่างสวน</h2>
    <div class="chart-wrap chart-wrap--horizontal">
        <?php foreach ($supplierChart as $supplierChartItem): ?>
            <div class="chart-row">
                <span class="chart-row__label"><?= htmlspecialchars($supplierChartItem['name']) ?></span>
                <span class="chart-bar-bg"><span class="chart-bar-fill" style="width: <?= number_format($supplierChartItem['percent'], 2, '.', '') ?>%"></span></span>
                <strong class="chart-row__value"><?= number_format($supplierChartItem['average_cost_per_good_coconut'], 2) ?> บาท</strong>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
