<?php
/**
 * public/processing-log.php
 * ----------------------------------------------------------
 * บันทึกการผลิต 2 ขั้นตอนที่ต่อเนื่องกัน แต่คนละวันที่กันได้:
 * 1) การเฉาะ (cracking_logs)  2) การสี (staining_logs)
 * แยกเป็น 2 ฟอร์มอิสระ (ไม่ใช่ฟอร์มเดียวเหมือน daily-log.php)
 * เพราะสีมักทำจากล็อตที่เฉาะไว้เมื่อวาน คนละวันที่กับตอนบันทึกเฉาะ
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'บันทึกการผลิต (เฉาะ/สี)';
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
 * validateNonNegativeInt()
 * ใช้กับช่องที่ "ห้ามว่าง ห้ามติดลบ"
 */
function validateNonNegativeInt(string $raw, string $label, array &$errors): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        $errors[] = "กรุณากรอก{$label}";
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
 * ใช้กับช่องที่ "ไม่บังคับกรอก" แต่ถ้ากรอกมาต้องไม่ติดลบ (meat_kg ฯลฯ)
 * ว่าง -> คืน null (ไม่ error, จะบันทึกเป็น NULL ในฐานข้อมูล)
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

/**
 * findOrCreateProductionDay()
 * ใช้ร่วมกันทั้งฟอร์มเฉาะและฟอร์มสี — หาแถว production_days ของวันที่
 * กำหนด ถ้ายังไม่มีให้สร้างใหม่ ถ้ามีแล้วคืน id เดิม ไม่สร้างซ้ำ
 */
function findOrCreateProductionDay(PDO $pdo, string $workDate): int
{
    $find = $pdo->prepare('SELECT id FROM production_days WHERE work_date = ?');
    $find->execute([$workDate]);
    $id = $find->fetchColumn();

    if ($id === false) {
        $insert = $pdo->prepare('INSERT INTO production_days (work_date, is_working_day) VALUES (?, TRUE)');
        $insert->execute([$workDate]);
        return (int) $pdo->lastInsertId();
    }

    return (int) $id;
}

$wasteLevelLabels = [
    'none' => 'ไม่มี',
    'low' => 'น้อย',
    'normal' => 'ปกติ',
    'high' => 'เยอะ',
];

$selectedDate = $_GET['date'] ?? $today;
if (!isValidDate($selectedDate)) {
    $selectedDate = $today;
}

$crackingErrors = [];
$stainingErrors = [];
$successMessage = null;

$crackingFormValues = [
    'crack_date' => $selectedDate,
    'coconuts_cracked' => '',
    'waste_level' => '',
];
$stainingFormValues = [
    'stain_date' => $selectedDate,
    'source_day_id' => '',
    'meat_kg' => '',
    'skin_kg_estimate' => '',
    'dried_meat_waste_kg' => '',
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

$isCrackingSubmit = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_type'] ?? '') === 'cracking';
$isStainingSubmit = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_type'] ?? '') === 'staining';

if ($isCrackingSubmit) {
    $crackDate = trim($_POST['crack_date'] ?? '');
    $crackingFormValues['crack_date'] = $crackDate !== '' ? $crackDate : $today;
    $crackingFormValues['coconuts_cracked'] = trim($_POST['coconuts_cracked'] ?? '');
    $crackingFormValues['waste_level'] = trim($_POST['waste_level'] ?? '');

    if (!isValidDate($crackingFormValues['crack_date'])) {
        $crackingErrors[] = 'วันที่ไม่ถูกต้อง';
    }

    $coconutsCracked = validateNonNegativeInt($crackingFormValues['coconuts_cracked'], 'จำนวนลูกที่เฉาะ', $crackingErrors);

    $wasteLevel = $crackingFormValues['waste_level'];
    if ($wasteLevel !== '' && !isset($wasteLevelLabels[$wasteLevel])) {
        $crackingErrors[] = 'ระดับของเสียไม่ถูกต้อง';
    }

    if (empty($crackingErrors)) {
        try {
            $pdo->beginTransaction();
            $productionDayId = findOrCreateProductionDay($pdo, $crackingFormValues['crack_date']);

            $insertCracking = $pdo->prepare(
                'INSERT INTO cracking_logs (production_day_id, coconuts_cracked, waste_level)
                 VALUES (?, ?, ?)'
            );
            $insertCracking->execute([
                $productionDayId,
                $coconutsCracked,
                $wasteLevel === '' ? null : $wasteLevel,
            ]);

            $pdo->commit();

            // redirect-after-post กันบันทึกซ้ำเวลาผู้ใช้กด refresh
            header('Location: processing-log.php?date=' . urlencode($crackingFormValues['crack_date']) . '&success=cracking');
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            $crackingErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }

    $selectedDate = $crackingFormValues['crack_date'];
    $stainingFormValues['stain_date'] = $selectedDate;
}

if ($isStainingSubmit) {
    $stainDate = trim($_POST['stain_date'] ?? '');
    $stainingFormValues['stain_date'] = $stainDate !== '' ? $stainDate : $today;
    $stainingFormValues['source_day_id'] = trim($_POST['source_day_id'] ?? '');
    $stainingFormValues['meat_kg'] = trim($_POST['meat_kg'] ?? '');
    $stainingFormValues['skin_kg_estimate'] = trim($_POST['skin_kg_estimate'] ?? '');
    $stainingFormValues['dried_meat_waste_kg'] = trim($_POST['dried_meat_waste_kg'] ?? '');

    if (!isValidDate($stainingFormValues['stain_date'])) {
        $stainingErrors[] = 'วันที่ไม่ถูกต้อง';
    }

    $sourceDayId = null;
    if ($stainingFormValues['source_day_id'] !== '') {
        if (!ctype_digit($stainingFormValues['source_day_id'])) {
            $stainingErrors[] = 'วันที่เฉาะของล็อตนี้ไม่ถูกต้อง';
        } else {
            $sourceDayId = (int) $stainingFormValues['source_day_id'];
        }
    }

    $meatKg = validateOptionalNonNegativeDecimal($stainingFormValues['meat_kg'], 'น้ำหนักเนื้อขาว', $stainingErrors);
    $skinKgEstimate = validateOptionalNonNegativeDecimal($stainingFormValues['skin_kg_estimate'], 'น้ำหนักผิวมะพร้าวโดยประมาณ', $stainingErrors);
    $driedMeatWasteKg = validateOptionalNonNegativeDecimal($stainingFormValues['dried_meat_waste_kg'], 'น้ำหนักเนื้อเสียที่ตากไว้', $stainingErrors);

    if (empty($stainingErrors)) {
        try {
            $pdo->beginTransaction();
            $productionDayId = findOrCreateProductionDay($pdo, $stainingFormValues['stain_date']);

            $insertStaining = $pdo->prepare(
                'INSERT INTO staining_logs
                    (production_day_id, source_day_id, meat_kg, skin_kg_estimate, dried_meat_waste_kg)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insertStaining->execute([
                $productionDayId,
                $sourceDayId,
                $meatKg,
                $skinKgEstimate,
                $driedMeatWasteKg,
            ]);

            $pdo->commit();

            // redirect-after-post กันบันทึกซ้ำเวลาผู้ใช้กด refresh
            header('Location: processing-log.php?date=' . urlencode($stainingFormValues['stain_date']) . '&success=staining');
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            $stainingErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }

    $selectedDate = $stainingFormValues['stain_date'];
    $crackingFormValues['crack_date'] = $selectedDate;
}

$successType = $_GET['success'] ?? '';
if ($successType === 'cracking') {
    $successMessage = 'บันทึกข้อมูลการเฉาะเรียบร้อยแล้ว';
} elseif ($successType === 'staining') {
    $successMessage = 'บันทึกข้อมูลการสีเรียบร้อยแล้ว';
}

// ---- รายชื่อวันที่มีการเฉาะไว้แล้ว ใช้เป็นตัวเลือก "วันที่เฉาะของล็อตนี้" ----
$crackingDaysStmt = $pdo->query(
    'SELECT pd.id, pd.work_date, SUM(cl.coconuts_cracked) AS total_cracked
     FROM production_days pd
     JOIN cracking_logs cl ON cl.production_day_id = pd.id
     GROUP BY pd.id, pd.work_date
     ORDER BY pd.work_date DESC'
);
$crackingDayOptions = $crackingDaysStmt->fetchAll();

$referencedStmt = $pdo->query(
    'SELECT DISTINCT source_day_id FROM staining_logs WHERE source_day_id IS NOT NULL'
);
$referencedSourceDayIds = array_map('intval', $referencedStmt->fetchAll(PDO::FETCH_COLUMN));

// ตั้งค่า default ของ dropdown เป็นวันเฉาะล่าสุดที่ยังไม่เคยถูกอ้างอิงใน
// staining_logs มาก่อน — ยกเว้นตอนที่เพิ่ง submit ฟอร์มสีแล้ว error
// (กรณีนั้นให้แสดงค่าที่ผู้ใช้เพิ่งเลือกไว้แทน ไม่ทับ)
if ($stainingFormValues['source_day_id'] === '' && !$isStainingSubmit) {
    foreach ($crackingDayOptions as $day) {
        if (!in_array((int) $day['id'], $referencedSourceDayIds, true)) {
            $stainingFormValues['source_day_id'] = (string) $day['id'];
            break;
        }
    }
}

// ---- ดึงประวัติการบันทึกของวันที่เลือก (แสดงทุกรอบ ไม่ทับกัน) ----
$crackingHistory = [];
$stainingHistory = [];

$findDay = $pdo->prepare('SELECT id FROM production_days WHERE work_date = ?');
$findDay->execute([$selectedDate]);
$historyDayId = $findDay->fetchColumn();

if ($historyDayId !== false) {
    $crackingStmt = $pdo->prepare(
        'SELECT coconuts_cracked, waste_level FROM cracking_logs
         WHERE production_day_id = ? ORDER BY id ASC'
    );
    $crackingStmt->execute([$historyDayId]);
    $crackingHistory = $crackingStmt->fetchAll();

    $stainingStmt = $pdo->prepare(
        'SELECT s.meat_kg, s.skin_kg_estimate, s.dried_meat_waste_kg, pd2.work_date AS source_work_date
         FROM staining_logs s
         LEFT JOIN production_days pd2 ON pd2.id = s.source_day_id
         WHERE s.production_day_id = ?
         ORDER BY s.id ASC'
    );
    $stainingStmt->execute([$historyDayId]);
    $stainingHistory = $stainingStmt->fetchAll();
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">บันทึกการผลิต (เฉาะ/สี)</h1>

    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">1) บันทึกการเฉาะ</h2>

    <?php if (!empty($crackingErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($crackingErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="processing-log.php">
        <input type="hidden" name="form_type" value="cracking">
        <div class="form-group">
            <label for="crack_date">วันที่เฉาะ</label>
            <input type="date" id="crack_date" name="crack_date"
                   value="<?= htmlspecialchars($crackingFormValues['crack_date']) ?>" required>
            <p class="form-hint">แก้ไขวันที่ได้ ถ้าต้องการกรอกย้อนหลัง</p>
        </div>
        <div class="form-group">
            <label for="coconuts_cracked">จำนวนลูกที่เฉาะวันนี้</label>
            <input type="number" id="coconuts_cracked" name="coconuts_cracked" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($crackingFormValues['coconuts_cracked']) ?>" required>
        </div>
        <div class="form-group">
            <label for="waste_level">ระดับของเสีย</label>
            <select id="waste_level" name="waste_level">
                <option value="" <?= $crackingFormValues['waste_level'] === '' ? 'selected' : '' ?>>-- ไม่ระบุ --</option>
                <?php foreach ($wasteLevelLabels as $value => $label): ?>
                <option value="<?= htmlspecialchars($value) ?>"
                    <?= $crackingFormValues['waste_level'] === $value ? 'selected' : '' ?>>
                    <?= htmlspecialchars($label) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>

        <button type="submit" class="btn btn-primary">บันทึกการเฉาะ</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">2) บันทึกการสี</h2>

    <?php if (!empty($stainingErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($stainingErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="processing-log.php">
        <input type="hidden" name="form_type" value="staining">
        <div class="form-group">
            <label for="stain_date">วันที่สี</label>
            <input type="date" id="stain_date" name="stain_date"
                   value="<?= htmlspecialchars($stainingFormValues['stain_date']) ?>" required>
            <p class="form-hint">แก้ไขวันที่ได้ ถ้าต้องการกรอกย้อนหลัง</p>
        </div>
        <div class="form-group">
            <label for="source_day_id">วันที่เฉาะของล็อตนี้</label>
            <select id="source_day_id" name="source_day_id">
                <option value="" <?= $stainingFormValues['source_day_id'] === '' ? 'selected' : '' ?>>-- ไม่ระบุ / เลือกเอง --</option>
                <?php foreach ($crackingDayOptions as $day): ?>
                <option value="<?= (int) $day['id'] ?>"
                    <?= $stainingFormValues['source_day_id'] === (string) $day['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($day['work_date']) ?> (เฉาะไว้ <?= (int) $day['total_cracked'] ?> ลูก)
                </option>
                <?php endforeach; ?>
            </select>
            <p class="form-hint">เลือกวันที่เฉาะไว้เพื่อตามรอยล็อตนี้ ถ้าไม่ทราบปล่อยว่างได้</p>
        </div>
        <div class="form-group">
            <label for="meat_kg">เนื้อขาวที่ได้ (กก.) — ไม่บังคับ</label>
            <input type="number" id="meat_kg" name="meat_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($stainingFormValues['meat_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="skin_kg_estimate">ผิวมะพร้าวโดยประมาณ (กก.) — ไม่บังคับ</label>
            <input type="number" id="skin_kg_estimate" name="skin_kg_estimate" min="0" step="0.01"
                   value="<?= htmlspecialchars($stainingFormValues['skin_kg_estimate']) ?>">
        </div>
        <div class="form-group">
            <label for="dried_meat_waste_kg">เนื้อเสียที่ตากไว้วันนี้ (กก.) — ไม่บังคับ</label>
            <input type="number" id="dried_meat_waste_kg" name="dried_meat_waste_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($stainingFormValues['dried_meat_waste_kg']) ?>">
        </div>

        <button type="submit" class="btn btn-primary">บันทึกการสี</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">ดูประวัติวันที่อื่น</h2>
    <form method="get" action="processing-log.php" class="date-picker-form">
        <div class="form-group">
            <label for="history_date">เลือกวันที่</label>
            <input type="date" id="history_date" name="date" value="<?= htmlspecialchars($selectedDate) ?>">
        </div>
        <button type="submit" class="btn btn-secondary">ดูประวัติ</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการเฉาะ วันที่ <?= htmlspecialchars($selectedDate) ?>
        <span class="badge-count"><?= count($crackingHistory) ?> รายการ</span>
    </h2>
    <?php if (empty($crackingHistory)): ?>
        <p>ยังไม่มีการบันทึกการเฉาะในวันนี้</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>รอบที่</th><th>จำนวนลูกที่เฉาะ</th><th>ระดับของเสีย</th></tr>
            </thead>
            <tbody>
                <?php foreach ($crackingHistory as $i => $row): ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= (int) $row['coconuts_cracked'] ?></td>
                    <td><?= htmlspecialchars($wasteLevelLabels[$row['waste_level']] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการสี วันที่ <?= htmlspecialchars($selectedDate) ?>
        <span class="badge-count"><?= count($stainingHistory) ?> รายการ</span>
    </h2>
    <?php if (empty($stainingHistory)): ?>
        <p>ยังไม่มีการบันทึกการสีในวันนี้</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>รอบที่</th>
                    <th>เนื้อขาว (กก.)</th>
                    <th>ผิวมะพร้าว (กก.)</th>
                    <th>เนื้อเสียที่ตาก (กก.)</th>
                    <th>ล็อตจากวันที่เฉาะ</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($stainingHistory as $i => $row): ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= $row['meat_kg'] !== null ? htmlspecialchars($row['meat_kg']) : '-' ?></td>
                    <td><?= $row['skin_kg_estimate'] !== null ? htmlspecialchars($row['skin_kg_estimate']) : '-' ?></td>
                    <td><?= $row['dried_meat_waste_kg'] !== null ? htmlspecialchars($row['dried_meat_waste_kg']) : '-' ?></td>
                    <td><?= htmlspecialchars($row['source_work_date'] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
