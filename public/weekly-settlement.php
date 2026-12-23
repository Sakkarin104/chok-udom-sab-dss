<?php
/**
 * public/weekly-settlement.php
 * ----------------------------------------------------------
 * ราคา+ยอดขายรายสัปดาห์ของน้ำมะพร้าวและเนื้อขาว — 2 จังหวะ
 * เวลาที่ต่างกันจริง: ราคาที่แจ้งล่วงหน้าทุกวันอาทิตย์ (weekly_price_quotes)
 * vs ยอดจริงที่คนกลางสรุปให้ทีหลัง (weekly_settlements)
 * ทั้งสองตารางใช้ week_start_date เป็น key คู่กัน แต่ละสัปดาห์บันทึก
 * ได้แค่ 1 แถวต่อฟอร์ม — บันทึกซ้ำสัปดาห์เดิมจะ UPDATE ของเดิมแทน
 * insert ซ้ำ (ทำที่ระดับแอป เพราะ weekly_settlements ไม่มี UNIQUE
 * constraint ในฐานข้อมูล แต่ธุรกิจจริงมีแค่ 1 ยอดสรุปต่อสัปดาห์)
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'ราคา/ยอดขายรายสัปดาห์ (น้ำ+เนื้อขาว)';

/**
 * isValidDate()
 * ตรวจรูปแบบ YYYY-MM-DD และว่าเป็นวันที่จริง
 */
function isValidDate(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    return checkdate($m, $d, $y);
}

/**
 * validateOptionalNonNegativeInt()
 * ว่าง -> null (ไม่ error), มีค่า -> ต้องเป็นจำนวนเต็มไม่ติดลบ
 */
function validateOptionalNonNegativeInt(string $raw, string $label, array &$errors): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!ctype_digit($raw)) {
        $errors[] = "{$label}ต้องเป็นตัวเลขจำนวนเต็ม ไม่ติดลบ";
        return null;
    }
    return (int) $raw;
}

/**
 * validateOptionalNonNegativeDecimal()
 * ว่าง -> null (ไม่ error), มีค่า -> ต้องไม่ติดลบ
 */
function validateOptionalNonNegativeDecimal(string $raw, string $label, array &$errors): ?float
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!is_numeric($raw) || (float) $raw < 0) {
        $errors[] = "{$label}ต้องเป็นตัวเลขไม่ติดลบ";
        return null;
    }
    return (float) $raw;
}

// ---- วันอาทิตย์ที่ใกล้ที่สุด ใช้เป็นค่า default ของ week_start_date ----
$todayDow = (int) date('w'); // 0 = อาทิตย์ ... 6 = เสาร์
$daysSincePastSunday = $todayDow;
$daysToNextSunday = (7 - $todayDow) % 7;
if ($daysSincePastSunday <= $daysToNextSunday) {
    $nearestSunday = date('Y-m-d', strtotime("-{$daysSincePastSunday} days"));
} else {
    $nearestSunday = date('Y-m-d', strtotime("+{$daysToNextSunday} days"));
}
$nearestSundayPlus6 = date('Y-m-d', strtotime($nearestSunday . ' +6 days'));

$paymentStatusLabels = [
    'pending' => 'รอยืนยัน',
    'confirmed' => 'ยืนยันแล้ว',
];

$quoteErrors = [];
$quoteFormValues = [
    'week_start_date' => $nearestSunday,
    'water_price_per_bag' => '',
    'meat_price_per_kg' => '',
    'notes' => '',
];

$settlementErrors = [];
$settlementFormValues = [
    'week_start_date' => $nearestSunday,
    'week_end_date' => $nearestSundayPlus6,
    'water_bags' => '',
    'water_revenue' => '',
    'meat_kg' => '',
    'meat_revenue' => '',
    'payment_status' => 'pending',
    'notes' => '',
];

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="card"><p class="alert alert-error">เชื่อมต่อฐานข้อมูลไม่สำเร็จ: '
        . htmlspecialchars($e->getMessage()) . '</p></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$formType = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['form_type'] ?? '') : '';

// ---- 1) ราคาที่แจ้งล่วงหน้า ----
if ($formType === 'quote') {
    $quoteFormValues['week_start_date'] = trim($_POST['week_start_date'] ?? '');
    $quoteFormValues['water_price_per_bag'] = trim($_POST['water_price_per_bag'] ?? '');
    $quoteFormValues['meat_price_per_kg'] = trim($_POST['meat_price_per_kg'] ?? '');
    $quoteFormValues['notes'] = trim($_POST['notes'] ?? '');

    if (!isValidDate($quoteFormValues['week_start_date'])) {
        $quoteErrors[] = 'กรุณาเลือกวันเริ่มสัปดาห์ให้ถูกต้อง';
    }

    $waterPrice = validateOptionalNonNegativeDecimal($quoteFormValues['water_price_per_bag'], 'ราคาน้ำต่อถุง', $quoteErrors);
    $meatPrice = validateOptionalNonNegativeDecimal($quoteFormValues['meat_price_per_kg'], 'ราคาเนื้อขาวต่อกก.', $quoteErrors);
    $notes = $quoteFormValues['notes'] !== '' ? $quoteFormValues['notes'] : null;

    if (empty($quoteErrors)) {
        try {
            $find = $pdo->prepare('SELECT id FROM weekly_price_quotes WHERE week_start_date = ?');
            $find->execute([$quoteFormValues['week_start_date']]);
            $existingId = $find->fetchColumn();

            if ($existingId !== false) {
                $update = $pdo->prepare(
                    'UPDATE weekly_price_quotes SET water_price_per_bag = ?, meat_price_per_kg = ?, notes = ?
                     WHERE id = ?'
                );
                $update->execute([$waterPrice, $meatPrice, $notes, $existingId]);
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO weekly_price_quotes (week_start_date, water_price_per_bag, meat_price_per_kg, notes)
                     VALUES (?, ?, ?, ?)'
                );
                $insert->execute([$quoteFormValues['week_start_date'], $waterPrice, $meatPrice, $notes]);
            }

            header('Location: weekly-settlement.php?success=quote');
            exit;
        } catch (PDOException $e) {
            $quoteErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- 2) ยอดจริงที่คนกลางสรุปให้ ----
if ($formType === 'settlement') {
    $settlementFormValues['week_start_date'] = trim($_POST['week_start_date'] ?? '');
    $settlementFormValues['week_end_date'] = trim($_POST['week_end_date'] ?? '');
    $settlementFormValues['water_bags'] = trim($_POST['water_bags'] ?? '');
    $settlementFormValues['water_revenue'] = trim($_POST['water_revenue'] ?? '');
    $settlementFormValues['meat_kg'] = trim($_POST['meat_kg'] ?? '');
    $settlementFormValues['meat_revenue'] = trim($_POST['meat_revenue'] ?? '');
    $settlementFormValues['payment_status'] = ($_POST['payment_status'] ?? '') === 'confirmed' ? 'confirmed' : 'pending';
    $settlementFormValues['notes'] = trim($_POST['notes'] ?? '');

    if (!isValidDate($settlementFormValues['week_start_date'])) {
        $settlementErrors[] = 'กรุณาเลือกวันเริ่มสัปดาห์ให้ถูกต้อง';
    }
    if (!isValidDate($settlementFormValues['week_end_date'])) {
        $settlementErrors[] = 'กรุณาเลือกวันสิ้นสุดสัปดาห์ให้ถูกต้อง';
    }

    $waterBags = validateOptionalNonNegativeInt($settlementFormValues['water_bags'], 'จำนวนถุงน้ำ', $settlementErrors);
    $waterRevenue = validateOptionalNonNegativeDecimal($settlementFormValues['water_revenue'], 'ยอดขายน้ำ', $settlementErrors);
    $meatKg = validateOptionalNonNegativeDecimal($settlementFormValues['meat_kg'], 'จำนวนกก. เนื้อขาว', $settlementErrors);
    $meatRevenue = validateOptionalNonNegativeDecimal($settlementFormValues['meat_revenue'], 'ยอดขายเนื้อ', $settlementErrors);
    $notes = $settlementFormValues['notes'] !== '' ? $settlementFormValues['notes'] : null;

    if (empty($settlementErrors)) {
        try {
            $find = $pdo->prepare('SELECT id FROM weekly_settlements WHERE week_start_date = ?');
            $find->execute([$settlementFormValues['week_start_date']]);
            $existingId = $find->fetchColumn();

            if ($existingId !== false) {
                $update = $pdo->prepare(
                    'UPDATE weekly_settlements SET week_end_date = ?, water_bags = ?, water_revenue = ?,
                        meat_kg = ?, meat_revenue = ?, payment_status = ?, notes = ?
                     WHERE id = ?'
                );
                $update->execute([
                    $settlementFormValues['week_end_date'], $waterBags, $waterRevenue,
                    $meatKg, $meatRevenue, $settlementFormValues['payment_status'], $notes, $existingId,
                ]);
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO weekly_settlements
                        (week_start_date, week_end_date, water_bags, water_revenue, meat_kg, meat_revenue, payment_status, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([
                    $settlementFormValues['week_start_date'], $settlementFormValues['week_end_date'],
                    $waterBags, $waterRevenue, $meatKg, $meatRevenue,
                    $settlementFormValues['payment_status'], $notes,
                ]);
            }

            header('Location: weekly-settlement.php?success=settlement');
            exit;
        } catch (PDOException $e) {
            $settlementErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- ข้อความยืนยันหลัง redirect ----
$successMessages = [
    'quote' => 'บันทึกราคาที่แจ้งล่วงหน้าเรียบร้อยแล้ว',
    'settlement' => 'บันทึกยอดขายจริงเรียบร้อยแล้ว',
];
$successMessage = $successMessages[$_GET['success'] ?? ''] ?? null;

// ---- ประวัติรายสัปดาห์ 8 สัปดาห์ล่าสุด (รวมราคาที่แจ้ง + ยอดจริง) ----
$historyStart = date('Y-m-d', strtotime('-8 weeks'));
$historyStmt = $pdo->prepare(
    'SELECT
        w.week_start_date,
        q.water_price_per_bag, q.meat_price_per_kg,
        s.week_end_date, s.water_bags, s.water_revenue, s.meat_kg, s.meat_revenue, s.payment_status
     FROM (
        SELECT week_start_date FROM weekly_price_quotes WHERE week_start_date >= ?
        UNION
        SELECT week_start_date FROM weekly_settlements WHERE week_start_date >= ?
     ) w
     LEFT JOIN weekly_price_quotes q ON q.week_start_date = w.week_start_date
     LEFT JOIN weekly_settlements s ON s.week_start_date = w.week_start_date
     ORDER BY w.week_start_date DESC'
);
$historyStmt->execute([$historyStart, $historyStart]);
$history = $historyStmt->fetchAll();

$quoteChart = [];
foreach ($history as $historyRow) {
    if ($historyRow['water_price_per_bag'] === null && $historyRow['meat_price_per_kg'] === null) {
        continue;
    }
    $quoteChart[] = [
        'label' => date('d/m', strtotime($historyRow['week_start_date'])),
        'water' => (float) ($historyRow['water_price_per_bag'] ?? 0),
        'meat' => (float) ($historyRow['meat_price_per_kg'] ?? 0),
    ];
}
$quoteChart = array_slice(array_reverse($quoteChart), -8);
$quoteChartMax = !empty($quoteChart)
    ? max(array_merge(array_column($quoteChart, 'water'), array_column($quoteChart, 'meat')))
    : 0;
foreach ($quoteChart as &$quoteItem) {
    $quoteItem['waterPercent'] = $quoteChartMax > 0 ? ($quoteItem['water'] / $quoteChartMax) * 100 : 0;
    $quoteItem['meatPercent'] = $quoteChartMax > 0 ? ($quoteItem['meat'] / $quoteChartMax) * 100 : 0;
}
unset($quoteItem);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">ราคา/ยอดขายรายสัปดาห์ (น้ำ+เนื้อขาว)</h1>
    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">1) ราคาที่แจ้งล่วงหน้า</h2>

    <?php if (!empty($quoteErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($quoteErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="weekly-settlement.php">
        <input type="hidden" name="form_type" value="quote">
        <div class="form-group">
            <label for="quote_week_start_date">วันเริ่มสัปดาห์</label>
            <input type="date" id="quote_week_start_date" name="week_start_date"
                   value="<?= htmlspecialchars($quoteFormValues['week_start_date']) ?>" required>
            <p class="form-hint">แนะนำให้เลือกวันอาทิตย์ แต่ไม่บังคับ — บันทึกซ้ำสัปดาห์เดิมจะแก้ไขของเดิมให้อัตโนมัติ</p>
        </div>
        <div class="form-group">
            <label for="water_price_per_bag">ราคาน้ำต่อถุง (บาท) — ไม่บังคับ</label>
            <input type="number" id="water_price_per_bag" name="water_price_per_bag" min="0" step="0.01"
                   value="<?= htmlspecialchars($quoteFormValues['water_price_per_bag']) ?>">
        </div>
        <div class="form-group">
            <label for="meat_price_per_kg">ราคาเนื้อขาวต่อกก. (บาท) — ไม่บังคับ</label>
            <input type="number" id="meat_price_per_kg" name="meat_price_per_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($quoteFormValues['meat_price_per_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="quote_notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="quote_notes" name="notes"><?= htmlspecialchars($quoteFormValues['notes']) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกราคาที่แจ้งไว้</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">2) ยอดจริงที่คนกลางสรุปให้</h2>

    <?php if (!empty($settlementErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($settlementErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="weekly-settlement.php">
        <input type="hidden" name="form_type" value="settlement">
        <div class="form-group">
            <label for="settlement_week_start_date">วันเริ่มสัปดาห์</label>
            <input type="date" id="settlement_week_start_date" name="week_start_date"
                   value="<?= htmlspecialchars($settlementFormValues['week_start_date']) ?>" required>
            <p class="form-hint">บันทึกซ้ำสัปดาห์เดิมจะแก้ไขของเดิมให้อัตโนมัติ</p>
        </div>
        <div class="form-group">
            <label for="settlement_week_end_date">วันสิ้นสุดสัปดาห์</label>
            <input type="date" id="settlement_week_end_date" name="week_end_date"
                   value="<?= htmlspecialchars($settlementFormValues['week_end_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="water_bags">จำนวนถุงน้ำ — ไม่บังคับ</label>
            <input type="number" id="water_bags" name="water_bags" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($settlementFormValues['water_bags']) ?>">
        </div>
        <div class="form-group">
            <label for="water_revenue">ยอดขายน้ำ (บาท) — ไม่บังคับ</label>
            <input type="number" id="water_revenue" name="water_revenue" min="0" step="0.01"
                   value="<?= htmlspecialchars($settlementFormValues['water_revenue']) ?>">
        </div>
        <div class="form-group">
            <label for="meat_kg">จำนวนกก. เนื้อขาว — ไม่บังคับ</label>
            <input type="number" id="meat_kg" name="meat_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($settlementFormValues['meat_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="meat_revenue">ยอดขายเนื้อ (บาท) — ไม่บังคับ</label>
            <input type="number" id="meat_revenue" name="meat_revenue" min="0" step="0.01"
                   value="<?= htmlspecialchars($settlementFormValues['meat_revenue']) ?>">
        </div>
        <div class="form-group">
            <label for="payment_status">สถานะ</label>
            <select id="payment_status" name="payment_status">
                <?php foreach ($paymentStatusLabels as $value => $label): ?>
                <option value="<?= htmlspecialchars($value) ?>"
                    <?= $settlementFormValues['payment_status'] === $value ? 'selected' : '' ?>>
                    <?= htmlspecialchars($label) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="settlement_notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="settlement_notes" name="notes"><?= htmlspecialchars($settlementFormValues['notes']) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกยอดจริง</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติรายสัปดาห์ 8 สัปดาห์ล่าสุด
        <span class="badge-count"><?= count($history) ?> สัปดาห์</span>
    </h2>
    <?php if (empty($history)): ?>
        <p>ยังไม่มีข้อมูลราคาหรือยอดขายรายสัปดาห์</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ช่วงสัปดาห์</th>
                    <th>ราคาน้ำที่แจ้งไว้</th>
                    <th>ราคาเนื้อที่แจ้งไว้</th>
                    <th>ถุงน้ำจริง</th>
                    <th>ยอดน้ำจริง</th>
                    <th>กก.เนื้อจริง</th>
                    <th>ยอดเนื้อจริง</th>
                    <th>รวมยอด</th>
                    <th>สถานะ</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($history as $row): ?>
                <?php
                    $hasRevenue = $row['water_revenue'] !== null || $row['meat_revenue'] !== null;
                    $totalRevenue = ((float) ($row['water_revenue'] ?? 0)) + ((float) ($row['meat_revenue'] ?? 0));
                    $weekRange = $row['week_end_date'] !== null
                        ? htmlspecialchars($row['week_start_date']) . ' ถึง ' . htmlspecialchars($row['week_end_date'])
                        : htmlspecialchars($row['week_start_date']);
                ?>
                <tr>
                    <td><?= $weekRange ?></td>
                    <td><?= $row['water_price_per_bag'] !== null ? htmlspecialchars($row['water_price_per_bag']) : '-' ?></td>
                    <td><?= $row['meat_price_per_kg'] !== null ? htmlspecialchars($row['meat_price_per_kg']) : '-' ?></td>
                    <td><?= $row['water_bags'] !== null ? (int) $row['water_bags'] : '-' ?></td>
                    <td><?= $row['water_revenue'] !== null ? number_format((float) $row['water_revenue'], 2) : '-' ?></td>
                    <td><?= $row['meat_kg'] !== null ? htmlspecialchars($row['meat_kg']) : '-' ?></td>
                    <td><?= $row['meat_revenue'] !== null ? number_format((float) $row['meat_revenue'], 2) : '-' ?></td>
                    <td><?= $hasRevenue ? number_format($totalRevenue, 2) : '-' ?></td>
                    <td>
                        <?php if ($row['payment_status'] === 'pending'): ?>
                            <span class="badge-pending">รอยืนยัน</span>
                        <?php elseif ($row['payment_status'] === 'confirmed'): ?>
                            <span class="badge-confirmed">ยืนยันแล้ว</span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if (!empty($quoteChart)): ?>
<div class="card chart-card" data-reveal>
    <h2 class="section-title">แนวโน้มราคาน้ำ/เนื้อขาวรายสัปดาห์</h2>
    <div class="chart-legend"><span class="chart-legend__water">ราคาน้ำ</span><span class="chart-legend__meat">ราคาเนื้อขาว</span></div>
    <div class="chart-wrap chart-wrap--vertical">
        <?php foreach ($quoteChart as $quoteItem): ?>
            <div class="chart-column">
                <div class="chart-column__bars">
                    <span class="chart-bar-bg chart-bar-bg--vertical"><span class="chart-bar-fill chart-bar-fill--water" style="height: <?= number_format($quoteItem['waterPercent'], 2, '.', '') ?>%"></span></span>
                    <span class="chart-bar-bg chart-bar-bg--vertical"><span class="chart-bar-fill chart-bar-fill--meat" style="height: <?= number_format($quoteItem['meatPercent'], 2, '.', '') ?>%"></span></span>
                </div>
                <span class="chart-column__label"><?= htmlspecialchars($quoteItem['label']) ?></span>
                <span class="chart-column__value"><?= number_format($quoteItem['water'], 2) ?> / <?= number_format($quoteItem['meat'], 2) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
