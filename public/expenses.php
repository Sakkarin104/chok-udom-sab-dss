<?php
/**
 * public/expenses.php
 * ----------------------------------------------------------
 * บันทึกค่าใช้จ่ายเบ็ดเตล็ด (expenses) — น้ำมัน/น้ำแข็ง/ถุงน้ำ/อื่นๆ
 * รายการอิสระ ไม่ผูกกับหน่วยผลผลิตหรือ production_days
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'ค่าใช้จ่าย';
$today = date('Y-m-d');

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
 * validateRequiredPositiveDecimal()
 * ใช้กับจำนวนเงิน — ห้ามว่าง ห้ามติดลบ และห้ามเป็น 0
 */
function validateRequiredPositiveDecimal(string $raw, string $label, array &$errors): ?float
{
    $raw = trim($raw);
    if ($raw === '') {
        $errors[] = "กรุณากรอก{$label}";
        return null;
    }
    if (!is_numeric($raw) || (float) $raw <= 0) {
        $errors[] = "{$label}ต้องเป็นตัวเลขมากกว่า 0";
        return null;
    }
    return (float) $raw;
}

$categoryLabels = [
    'fuel' => 'น้ำมัน',
    'ice' => 'น้ำแข็ง',
    'bag' => 'ถุงน้ำ',
    'other' => 'อื่นๆ',
];

$errors = [];
$formValues = [
    'expense_date' => $today,
    'category' => 'fuel',
    'amount' => '',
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formValues['expense_date'] = trim($_POST['expense_date'] ?? '');
    if ($formValues['expense_date'] === '') {
        $formValues['expense_date'] = $today;
    }
    $formValues['category'] = trim($_POST['category'] ?? '');
    $formValues['amount'] = trim($_POST['amount'] ?? '');
    $formValues['notes'] = trim($_POST['notes'] ?? '');

    if (!isValidDate($formValues['expense_date'])) {
        $errors[] = 'วันที่ไม่ถูกต้อง';
    }

    if (!isset($categoryLabels[$formValues['category']])) {
        $errors[] = 'กรุณาเลือกประเภทค่าใช้จ่าย';
    }

    $amount = validateRequiredPositiveDecimal($formValues['amount'], 'จำนวนเงิน', $errors);
    $notes = $formValues['notes'] !== '' ? $formValues['notes'] : null;

    if (empty($errors)) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO expenses (expense_date, category, amount, notes) VALUES (?, ?, ?, ?)'
            );
            $insert->execute([$formValues['expense_date'], $formValues['category'], $amount, $notes]);

            header('Location: expenses.php?success=1');
            exit;
        } catch (PDOException $e) {
            $errors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

$successMessage = ($_GET['success'] ?? '') === '1' ? 'บันทึกค่าใช้จ่ายเรียบร้อยแล้ว' : null;

// ---- ประวัติค่าใช้จ่าย 30 วันล่าสุด ----
$historyStart = date('Y-m-d', strtotime('-29 days'));
$historyStmt = $pdo->prepare(
    'SELECT expense_date, category, amount, notes FROM expenses
     WHERE expense_date >= ?
     ORDER BY expense_date DESC, id DESC'
);
$historyStmt->execute([$historyStart]);
$history = $historyStmt->fetchAll();

$categoryTotals = array_fill_keys(array_keys($categoryLabels), 0.0);
$grandTotal = 0.0;
foreach ($history as $row) {
    $categoryTotals[$row['category']] += (float) $row['amount'];
    $grandTotal += (float) $row['amount'];
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">ค่าใช้จ่าย</h1>

    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="expenses.php">
        <div class="form-group">
            <label for="expense_date">วันที่</label>
            <input type="date" id="expense_date" name="expense_date"
                   value="<?= htmlspecialchars($formValues['expense_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="category">ประเภท</label>
            <select id="category" name="category" required>
                <?php foreach ($categoryLabels as $value => $label): ?>
                <option value="<?= htmlspecialchars($value) ?>"
                    <?= $formValues['category'] === $value ? 'selected' : '' ?>>
                    <?= htmlspecialchars($label) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="amount">จำนวนเงิน (บาท)</label>
            <input type="number" id="amount" name="amount" min="0.01" step="0.01"
                   value="<?= htmlspecialchars($formValues['amount']) ?>" required>
        </div>
        <div class="form-group">
            <label for="notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="notes" name="notes"><?= htmlspecialchars($formValues['notes']) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกค่าใช้จ่าย</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติค่าใช้จ่าย 30 วันล่าสุด
        <span class="badge-count"><?= count($history) ?> รายการ</span>
    </h2>
    <?php if (empty($history)): ?>
        <p>ยังไม่มีค่าใช้จ่ายใน 30 วันที่ผ่านมา</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>วันที่</th><th>ประเภท</th><th>จำนวนเงิน (บาท)</th><th>หมายเหตุ</th></tr>
            </thead>
            <tbody>
                <?php foreach ($history as $row): ?>
                <tr>
                    <td><?= htmlspecialchars($row['expense_date']) ?></td>
                    <td><?= htmlspecialchars($categoryLabels[$row['category']] ?? $row['category']) ?></td>
                    <td><?= number_format((float) $row['amount'], 2) ?></td>
                    <td><?= $row['notes'] !== null && $row['notes'] !== '' ? htmlspecialchars($row['notes']) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <p style="margin-top:16px; font-size:1.2rem;">
            <strong>ยอดรวมทั้งหมด <?= number_format($grandTotal, 2) ?> บาท</strong>
        </p>
        <p class="form-hint">
            <?php
                $breakdownParts = [];
                foreach ($categoryLabels as $value => $label) {
                    if ($categoryTotals[$value] > 0) {
                        $breakdownParts[] = 'รวมค่า' . $label . ' ' . number_format($categoryTotals[$value], 2) . ' บาท';
                    }
                }
                echo htmlspecialchars(implode(', ', $breakdownParts));
            ?>
        </p>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
