<?php
/**
 * public/garden-deliveries.php
 * ----------------------------------------------------------
 * บันทึกการไปรับมะพร้าวจากสวน (garden_deliveries) — 1 แถว = 1 ครั้ง
 * ที่ไปขึ้น/รับของจากสวนนั้น มีต้นทุน 2 ก้อนที่แยกกันจริงในธุรกิจ:
 * ค่าแรงคนขึ้น (ผูกกับจำนวนต้น) กับค่าซื้อ+ค่าขน (ผูกกับจำนวนลูก)
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'รับมะพร้าวจากสวน';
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
 * validateOptionalNonNegativeInt()
 * ใช้กับช่องจำนวนที่ไม่บังคับกรอก (tree_count, coconut_count)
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
 * resolveRateWithDefault()
 * ใช้กับช่องอัตรา/ราคาที่มีค่า default และแก้ไขได้ (ไม่บังคับกรอก)
 * ว่าง -> ใช้ default, มีค่า -> ต้องไม่ติดลบ ไม่งั้น error + ใช้ default แทน
 */
function resolveRateWithDefault(string $raw, float $default, string $label, array &$errors): float
{
    $raw = trim($raw);
    if ($raw === '') {
        return $default;
    }
    if (!is_numeric($raw) || (float) $raw < 0) {
        $errors[] = "{$label}ต้องเป็นตัวเลขไม่ติดลบ";
        return $default;
    }
    return (float) $raw;
}

$errors = [];
$formValues = [
    'garden_id' => '',
    'delivery_date' => $today,
    'tree_count' => '',
    'tree_labor_rate' => '20.00',
    'coconut_count' => '',
    'coconut_price_rate' => '3.00',
    'coconut_carry_rate' => '1.00',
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
    $formValues['garden_id'] = trim($_POST['garden_id'] ?? '');
    $formValues['delivery_date'] = trim($_POST['delivery_date'] ?? '');
    if ($formValues['delivery_date'] === '') {
        $formValues['delivery_date'] = $today;
    }
    $formValues['tree_count'] = trim($_POST['tree_count'] ?? '');
    $formValues['tree_labor_rate'] = trim($_POST['tree_labor_rate'] ?? '');
    $formValues['coconut_count'] = trim($_POST['coconut_count'] ?? '');
    $formValues['coconut_price_rate'] = trim($_POST['coconut_price_rate'] ?? '');
    $formValues['coconut_carry_rate'] = trim($_POST['coconut_carry_rate'] ?? '');
    $formValues['notes'] = trim($_POST['notes'] ?? '');

    $gardenId = null;
    if ($formValues['garden_id'] === '' || !ctype_digit($formValues['garden_id'])) {
        $errors[] = 'กรุณาเลือกสวน';
    } else {
        $gardenId = (int) $formValues['garden_id'];
        $gardenCheck = $pdo->prepare('SELECT COUNT(*) FROM gardens WHERE id = ?');
        $gardenCheck->execute([$gardenId]);
        if ((int) $gardenCheck->fetchColumn() === 0) {
            $errors[] = 'ไม่พบสวนที่เลือก';
            $gardenId = null;
        }
    }

    if (!isValidDate($formValues['delivery_date'])) {
        $errors[] = 'วันที่ไม่ถูกต้อง';
    }

    $treeCount = validateOptionalNonNegativeInt($formValues['tree_count'], 'จำนวนต้นที่ขึ้น', $errors);
    $coconutCount = validateOptionalNonNegativeInt($formValues['coconut_count'], 'จำนวนลูกที่ซื้อ', $errors);
    $treeLaborRate = resolveRateWithDefault($formValues['tree_labor_rate'], 20.00, 'อัตราค่าแรงต่อต้น', $errors);
    $coconutPriceRate = resolveRateWithDefault($formValues['coconut_price_rate'], 3.00, 'ราคาซื้อต่อลูก', $errors);
    $coconutCarryRate = resolveRateWithDefault($formValues['coconut_carry_rate'], 1.00, 'ค่าขนต่อลูก', $errors);
    $notes = $formValues['notes'] !== '' ? $formValues['notes'] : null;

    if (empty($errors)) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO garden_deliveries
                    (garden_id, delivery_date, tree_count, tree_labor_rate,
                     coconut_count, coconut_price_rate, coconut_carry_rate, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $gardenId, $formValues['delivery_date'], $treeCount, $treeLaborRate,
                $coconutCount, $coconutPriceRate, $coconutCarryRate, $notes,
            ]);

            $laborCost = ($treeCount ?? 0) * $treeLaborRate;
            $purchaseCost = ($coconutCount ?? 0) * ($coconutPriceRate + $coconutCarryRate);
            $totalCost = $laborCost + $purchaseCost;

            $redirectParams = [
                'success' => 1,
                'labor' => number_format($laborCost, 2, '.', ''),
                'purchase' => number_format($purchaseCost, 2, '.', ''),
                'total' => number_format($totalCost, 2, '.', ''),
            ];
            header('Location: garden-deliveries.php?' . http_build_query($redirectParams));
            exit;
        } catch (PDOException $e) {
            $errors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- ข้อความยืนยันหลัง redirect พร้อมสรุปต้นทุน ----
$successSummary = null;
if (($_GET['success'] ?? '') === '1') {
    $laborRaw = $_GET['labor'] ?? '0';
    $purchaseRaw = $_GET['purchase'] ?? '0';
    $totalRaw = $_GET['total'] ?? '0';
    $successSummary = [
        'labor' => is_numeric($laborRaw) ? (float) $laborRaw : 0.0,
        'purchase' => is_numeric($purchaseRaw) ? (float) $purchaseRaw : 0.0,
        'total' => is_numeric($totalRaw) ? (float) $totalRaw : 0.0,
    ];
}

// ---- รายชื่อสวนสำหรับ dropdown ----
$gardensStmt = $pdo->query('SELECT id, name FROM gardens ORDER BY name ASC');
$gardens = $gardensStmt->fetchAll();

// ---- ประวัติการรับมะพร้าวจากสวน 30 วันล่าสุด ----
$historyStart = date('Y-m-d', strtotime('-29 days'));
$historyStmt = $pdo->prepare(
    'SELECT gd.delivery_date, g.name AS garden_name, gd.tree_count, gd.tree_labor_rate,
        gd.coconut_count, gd.coconut_price_rate, gd.coconut_carry_rate
     FROM garden_deliveries gd
     JOIN gardens g ON g.id = gd.garden_id
     WHERE gd.delivery_date >= ?
     ORDER BY gd.delivery_date DESC, gd.id DESC'
);
$historyStmt->execute([$historyStart]);
$history = $historyStmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">รับมะพร้าวจากสวน</h1>

    <?php if ($successSummary): ?>
        <p class="alert alert-success">✓ บันทึกข้อมูลเรียบร้อยแล้ว</p>
        <table>
            <tbody>
                <tr><th>ค่าแรงคนขึ้น</th><td><?= number_format($successSummary['labor'], 2) ?> บาท</td></tr>
                <tr><th>ค่าซื้อ+ค่าขน</th><td><?= number_format($successSummary['purchase'], 2) ?> บาท</td></tr>
                <tr><th>รวมทั้งหมด</th><td><strong><?= number_format($successSummary['total'], 2) ?> บาท</strong></td></tr>
            </tbody>
        </table>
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

    <?php if (empty($gardens)): ?>
        <p class="alert alert-warning">
            ยังไม่มีข้อมูลสวนในระบบ กรุณาไปเพิ่มสวนที่หน้า
            <a href="gardens.php">จัดการสวน</a> ก่อน
        </p>
    <?php else: ?>
    <form method="post" action="garden-deliveries.php">
        <div class="form-group">
            <label for="garden_id">สวน</label>
            <select id="garden_id" name="garden_id" required>
                <option value="">-- เลือกสวน --</option>
                <?php foreach ($gardens as $garden): ?>
                <option value="<?= (int) $garden['id'] ?>"
                    <?= $formValues['garden_id'] === (string) $garden['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($garden['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="delivery_date">วันที่ไปรับ</label>
            <input type="date" id="delivery_date" name="delivery_date"
                   value="<?= htmlspecialchars($formValues['delivery_date']) ?>" required>
        </div>

        <h2 class="section-title">ค่าแรงคนขึ้น</h2>
        <div class="form-group">
            <label for="tree_count">จำนวนต้นที่ขึ้น — ไม่บังคับ</label>
            <input type="number" id="tree_count" name="tree_count" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['tree_count']) ?>">
        </div>
        <div class="form-group">
            <label for="tree_labor_rate">อัตราค่าแรงต่อต้น (บาท)</label>
            <input type="number" id="tree_labor_rate" name="tree_labor_rate" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['tree_labor_rate']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 20.00 บาท/ต้น แก้ไขได้</p>
        </div>

        <h2 class="section-title">ค่าซื้อ + ค่าขน</h2>
        <div class="form-group">
            <label for="coconut_count">จำนวนลูกที่ซื้อ — ไม่บังคับ</label>
            <input type="number" id="coconut_count" name="coconut_count" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['coconut_count']) ?>">
        </div>
        <div class="form-group">
            <label for="coconut_price_rate">ราคาซื้อต่อลูก (บาท)</label>
            <input type="number" id="coconut_price_rate" name="coconut_price_rate" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['coconut_price_rate']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 3.00 บาท/ลูก แก้ไขได้</p>
        </div>
        <div class="form-group">
            <label for="coconut_carry_rate">ค่าขนต่อลูก (บาท)</label>
            <input type="number" id="coconut_carry_rate" name="coconut_carry_rate" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['coconut_carry_rate']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 1.00 บาท/ลูก แก้ไขได้</p>
        </div>

        <div class="form-group">
            <label for="notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="notes" name="notes"><?= htmlspecialchars($formValues['notes']) ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary">บันทึกการรับมะพร้าว</button>
    </form>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการรับมะพร้าวจากสวน 30 วันล่าสุด
        <span class="badge-count"><?= count($history) ?> รายการ</span>
    </h2>
    <?php if (empty($history)): ?>
        <p>ยังไม่มีการรับมะพร้าวจากสวนใน 30 วันที่ผ่านมา</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>วันที่</th>
                    <th>ชื่อสวน</th>
                    <th>จำนวนต้น</th>
                    <th>จำนวนลูก</th>
                    <th>ค่าแรงคนขึ้น</th>
                    <th>ค่าซื้อ+ค่าขน</th>
                    <th>รวมต้นทุน</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($history as $row): ?>
                <?php
                    $rowLabor = ((int) ($row['tree_count'] ?? 0)) * (float) $row['tree_labor_rate'];
                    $rowPurchase = ((int) ($row['coconut_count'] ?? 0)) * ((float) $row['coconut_price_rate'] + (float) $row['coconut_carry_rate']);
                    $rowTotal = $rowLabor + $rowPurchase;
                ?>
                <tr>
                    <td><?= htmlspecialchars($row['delivery_date']) ?></td>
                    <td><?= htmlspecialchars($row['garden_name']) ?></td>
                    <td><?= $row['tree_count'] !== null ? (int) $row['tree_count'] : '-' ?></td>
                    <td><?= $row['coconut_count'] !== null ? (int) $row['coconut_count'] : '-' ?></td>
                    <td><?= number_format($rowLabor, 2) ?></td>
                    <td><?= number_format($rowPurchase, 2) ?></td>
                    <td><?= number_format($rowTotal, 2) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
