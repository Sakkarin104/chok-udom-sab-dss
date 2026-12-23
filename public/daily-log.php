<?php
/**
 * public/daily-log.php
 * ----------------------------------------------------------
 * บันทึกประจำวัน — รวม 2 ขั้นตอนในฟอร์มเดียว:
 * 1) การปลอก (peeling_logs)  2) การคัด (sorting_logs)
 * ทั้งสองผูกกับ production_days ของวันที่เลือก ถ้ายังไม่มีแถวของ
 * วันนั้นจะสร้างให้อัตโนมัติ ถ้ามีแล้วจะใช้ id เดิม (ไม่สร้างซ้ำ)
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'บันทึกประจำวัน';
$today = date('Y-m-d');

/**
 * isValidDate()
 * ตรวจรูปแบบ YYYY-MM-DD และว่าเป็นวันที่จริง (กัน 2026-02-31 เป็นต้น)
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
 * ใช้กับช่องที่ "ห้ามว่าง ห้ามติดลบ" ทั้งหมด (จำนวนลูกทุกช่อง)
 * คืนค่า int เมื่อผ่าน หรือ null เมื่อไม่ผ่าน (พร้อมเติม $errors ให้)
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

$selectedDate = $_GET['date'] ?? $today;
if (!isValidDate($selectedDate)) {
    $selectedDate = $today;
}

$errors = [];
$successMessage = null;

// ค่าที่จะโชว์กลับในฟอร์ม (ตอน error ให้ผู้ใช้เห็นสิ่งที่กรอกไว้เดิม)
$formValues = [
    'work_date' => $selectedDate,
    'coconuts_peeled' => '',
    'wage_rate_per_coconut' => '0.80',
    'sell_whole_count' => '',
    'process_count' => '',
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
    $workDate = trim($_POST['work_date'] ?? '');
    $formValues['work_date'] = $workDate !== '' ? $workDate : $today;
    $formValues['coconuts_peeled'] = trim($_POST['coconuts_peeled'] ?? '');
    $formValues['wage_rate_per_coconut'] = trim($_POST['wage_rate_per_coconut'] ?? '');
    $formValues['sell_whole_count'] = trim($_POST['sell_whole_count'] ?? '');
    $formValues['process_count'] = trim($_POST['process_count'] ?? '');

    if (!isValidDate($formValues['work_date'])) {
        $errors[] = 'วันที่ไม่ถูกต้อง';
    }

    $coconutsPeeled = validateNonNegativeInt($formValues['coconuts_peeled'], 'จำนวนลูกที่ปลอกได้', $errors);
    $sellWholeCount = validateNonNegativeInt($formValues['sell_whole_count'], 'จำนวนที่คัดไปขายทั้งลูก', $errors);
    $processCount = validateNonNegativeInt($formValues['process_count'], 'จำนวนที่คัดไปแปรรูป', $errors);

    // อัตราค่าแรงต่อลูก — ไม่บังคับกรอก ถ้าว่างใช้ default 0.80 จากตาราง
    $wageRateRaw = $formValues['wage_rate_per_coconut'];
    if ($wageRateRaw === '') {
        $wageRate = 0.80;
    } elseif (!is_numeric($wageRateRaw) || (float) $wageRateRaw < 0) {
        $errors[] = 'อัตราค่าแรงต่อลูกต้องเป็นตัวเลขไม่ติดลบ';
        $wageRate = 0.80;
    } else {
        $wageRate = (float) $wageRateRaw;
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // หาแถว production_days ของวันนี้ ถ้ายังไม่มีให้สร้างใหม่
            $findDay = $pdo->prepare('SELECT id FROM production_days WHERE work_date = ?');
            $findDay->execute([$formValues['work_date']]);
            $productionDayId = $findDay->fetchColumn();

            if ($productionDayId === false) {
                $insertDay = $pdo->prepare(
                    'INSERT INTO production_days (work_date, is_working_day) VALUES (?, TRUE)'
                );
                $insertDay->execute([$formValues['work_date']]);
                $productionDayId = (int) $pdo->lastInsertId();
            }

            $insertPeeling = $pdo->prepare(
                'INSERT INTO peeling_logs (production_day_id, coconuts_peeled, wage_rate_per_coconut)
                 VALUES (?, ?, ?)'
            );
            $insertPeeling->execute([$productionDayId, $coconutsPeeled, $wageRate]);

            $insertSorting = $pdo->prepare(
                'INSERT INTO sorting_logs (production_day_id, sell_whole_count, process_count)
                 VALUES (?, ?, ?)'
            );
            $insertSorting->execute([$productionDayId, $sellWholeCount, $processCount]);

            $pdo->commit();

            // redirect-after-post กันบันทึกซ้ำเวลาผู้ใช้กด refresh
            header('Location: daily-log.php?date=' . urlencode($formValues['work_date']) . '&success=1');
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }

    $selectedDate = $formValues['work_date'];
}

if (($_GET['success'] ?? '') === '1') {
    $successMessage = 'บันทึกข้อมูลเรียบร้อยแล้ว';
}

// ---- ดึงประวัติการบันทึกของวันที่เลือก (แสดงทุกรอบ ไม่ทับกัน) ----
$peelingHistory = [];
$sortingHistory = [];

$findDay = $pdo->prepare('SELECT id FROM production_days WHERE work_date = ?');
$findDay->execute([$selectedDate]);
$historyDayId = $findDay->fetchColumn();

if ($historyDayId !== false) {
    $peelingStmt = $pdo->prepare(
        'SELECT coconuts_peeled, wage_rate_per_coconut FROM peeling_logs
         WHERE production_day_id = ? ORDER BY id ASC'
    );
    $peelingStmt->execute([$historyDayId]);
    $peelingHistory = $peelingStmt->fetchAll();

    $sortingStmt = $pdo->prepare(
        'SELECT sell_whole_count, process_count FROM sorting_logs
         WHERE production_day_id = ? ORDER BY id ASC'
    );
    $sortingStmt->execute([$historyDayId]);
    $sortingHistory = $sortingStmt->fetchAll();
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">บันทึกประจำวัน</h1>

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

    <form method="post" action="daily-log.php">
        <div class="form-group">
            <label for="work_date">วันที่</label>
            <input type="date" id="work_date" name="work_date"
                   value="<?= htmlspecialchars($formValues['work_date']) ?>" required>
            <p class="form-hint">แก้ไขวันที่ได้ ถ้าต้องการกรอกย้อนหลัง</p>
        </div>

        <h2 class="section-title">1) การปลอก</h2>
        <div class="form-group">
            <label for="coconuts_peeled">จำนวนลูกที่ปลอกได้วันนี้</label>
            <input type="number" id="coconuts_peeled" name="coconuts_peeled" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['coconuts_peeled']) ?>" required>
        </div>
        <div class="form-group">
            <label for="wage_rate_per_coconut">อัตราค่าแรงต่อลูก (บาท) — ไม่บังคับแก้ไข</label>
            <input type="number" id="wage_rate_per_coconut" name="wage_rate_per_coconut" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['wage_rate_per_coconut']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 0.80 บาท/ลูก ถ้าไม่แก้ไขจะใช้ค่านี้</p>
        </div>

        <h2 class="section-title">2) การคัด</h2>
        <div class="form-group">
            <label for="sell_whole_count">จำนวนที่คัดไปขายทั้งลูก</label>
            <input type="number" id="sell_whole_count" name="sell_whole_count" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['sell_whole_count']) ?>" required>
        </div>
        <div class="form-group">
            <label for="process_count">จำนวนที่คัดไปแปรรูป</label>
            <input type="number" id="process_count" name="process_count" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['process_count']) ?>" required>
        </div>

        <button type="submit" class="btn btn-primary">บันทึกข้อมูล</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">ดูประวัติวันที่อื่น</h2>
    <form method="get" action="daily-log.php" class="date-picker-form">
        <div class="form-group">
            <label for="history_date">เลือกวันที่</label>
            <input type="date" id="history_date" name="date" value="<?= htmlspecialchars($selectedDate) ?>">
        </div>
        <button type="submit" class="btn btn-secondary">ดูประวัติ</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการปลอก วันที่ <?= htmlspecialchars($selectedDate) ?>
        <span class="badge-count"><?= count($peelingHistory) ?> รายการ</span>
    </h2>
    <?php if (empty($peelingHistory)): ?>
        <p>ยังไม่มีการบันทึกการปลอกในวันนี้</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>รอบที่</th><th>จำนวนลูกที่ปลอก</th><th>อัตรา/ลูก (บาท)</th></tr>
            </thead>
            <tbody>
                <?php foreach ($peelingHistory as $i => $row): ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= (int) $row['coconuts_peeled'] ?></td>
                    <td><?= htmlspecialchars($row['wage_rate_per_coconut']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการคัด วันที่ <?= htmlspecialchars($selectedDate) ?>
        <span class="badge-count"><?= count($sortingHistory) ?> รายการ</span>
    </h2>
    <?php if (empty($sortingHistory)): ?>
        <p>ยังไม่มีการบันทึกการคัดในวันนี้</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>รอบที่</th><th>ขายทั้งลูก</th><th>แปรรูป</th></tr>
            </thead>
            <tbody>
                <?php foreach ($sortingHistory as $i => $row): ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= (int) $row['sell_whole_count'] ?></td>
                    <td><?= (int) $row['process_count'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
