<?php
/**
 * public/gardens.php
 * ----------------------------------------------------------
 * จัดการข้อมูลสวน (gardens) — ข้อมูลอ้างอิง ไม่ผูกกับการผลิตรายวัน
 * โดยตรง (ดูหมายเหตุใน schema.sql กลุ่ม A)
 * มี 2 ส่วน: เพิ่มสวนใหม่ และรายชื่อสวนทั้งหมด+แก้ไข
 * การแก้ไขแต่ละสวนใช้ ?edit=<id> เปิดฟอร์มแก้ไข + จัดการชื่อเรียกอื่น
 * (garden_aliases) แทนที่จะทำ JS toggle เพื่อให้เข้าใจง่ายไม่ต้องพึ่ง JS
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'จัดการสวน';

/**
 * validateOptionalNonNegativeDecimal()
 * ใช้กับช่องตัวเลขที่ไม่บังคับกรอก — ว่าง -> null, มีค่า -> ต้องไม่ติดลบ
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
 * phoneTelHref()
 * เอาเบอร์แรกจากช่อง phone (ที่อาจเก็บหลายเบอร์คั่นด้วย , / ; หรือเว้นวรรค)
 * มาตัดเหลือเฉพาะตัวเลขกับ + สำหรับใส่ใน href="tel:..." — ข้อความที่แสดงให้
 * ผู้ใช้เห็นยังเป็นค่าดิบทั้งหมดเหมือนเดิม ไม่ตัดทิ้ง
 */
function phoneTelHref(string $phone): string
{
    $parts = preg_split('/[\s,\/;]+/', trim($phone));
    $first = $parts[0] ?? '';
    return preg_replace('/[^0-9+]/', '', $first);
}

$addErrors = [];
$addDuplicateWarning = null;
$addFormValues = [
    'name' => '',
    'avg_daily_yield_normal' => '',
    'avg_daily_yield_low' => '',
    'expected_defect_rate' => '',
    'notes' => '',
    'contact_name' => '',
    'phone' => '',
    'address' => '',
    'pickup_note' => '',
    'confirm_duplicate' => '',
];

$editErrors = [];
$editDuplicateWarning = null;
$editGardenId = null;
$editFormValues = [
    'name' => '',
    'avg_daily_yield_normal' => '',
    'avg_daily_yield_low' => '',
    'expected_defect_rate' => '',
    'notes' => '',
    'contact_name' => '',
    'phone' => '',
    'address' => '',
    'pickup_note' => '',
    'confirm_duplicate' => '',
];

$aliasErrors = [];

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

// ---- เพิ่มสวนใหม่ ----
if ($formType === 'add_garden') {
    $addFormValues['name'] = trim($_POST['name'] ?? '');
    $addFormValues['avg_daily_yield_normal'] = trim($_POST['avg_daily_yield_normal'] ?? '');
    $addFormValues['avg_daily_yield_low'] = trim($_POST['avg_daily_yield_low'] ?? '');
    $addFormValues['expected_defect_rate'] = trim($_POST['expected_defect_rate'] ?? '');
    $addFormValues['notes'] = trim($_POST['notes'] ?? '');
    $addFormValues['contact_name'] = trim($_POST['contact_name'] ?? '');
    $addFormValues['phone'] = trim($_POST['phone'] ?? '');
    $addFormValues['address'] = trim($_POST['address'] ?? '');
    $addFormValues['pickup_note'] = trim($_POST['pickup_note'] ?? '');
    $addFormValues['confirm_duplicate'] = ($_POST['confirm_duplicate'] ?? '') === '1' ? '1' : '';

    if ($addFormValues['name'] === '') {
        $addErrors[] = 'กรุณากรอกชื่อสวน';
    }

    $yieldNormal = validateOptionalNonNegativeDecimal($addFormValues['avg_daily_yield_normal'], 'ผลผลิตเฉลี่ย/วัน ช่วงดก', $addErrors);
    $yieldLow = validateOptionalNonNegativeDecimal($addFormValues['avg_daily_yield_low'], 'ผลผลิตเฉลี่ย/วัน ช่วงขาดคอ', $addErrors);
    $defectRate = validateOptionalNonNegativeDecimal($addFormValues['expected_defect_rate'], 'อัตราของเสีย', $addErrors);
    $notes = $addFormValues['notes'] !== '' ? $addFormValues['notes'] : null;
    $contactName = $addFormValues['contact_name'] !== '' ? $addFormValues['contact_name'] : null;
    $phone = $addFormValues['phone'] !== '' ? $addFormValues['phone'] : null;
    $address = $addFormValues['address'] !== '' ? $addFormValues['address'] : null;
    $pickupNote = $addFormValues['pickup_note'] !== '' ? $addFormValues['pickup_note'] : null;

    if (empty($addErrors) && $addFormValues['confirm_duplicate'] !== '1') {
        $dupCheck = $pdo->prepare('SELECT COUNT(*) FROM gardens WHERE name = ?');
        $dupCheck->execute([$addFormValues['name']]);
        if ((int) $dupCheck->fetchColumn() > 0) {
            $addDuplicateWarning = 'มีชื่อสวน "' . $addFormValues['name'] . '" อยู่แล้วในระบบ '
                . 'ถ้าต้องการเพิ่มซ้ำจริงๆ ให้ติ๊กยืนยันด้านล่างแล้วกดบันทึกอีกครั้ง';
        }
    }

    if (empty($addErrors) && $addDuplicateWarning === null) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO gardens
                    (name, avg_daily_yield_normal, avg_daily_yield_low, expected_defect_rate, notes,
                     contact_name, phone, address, pickup_note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $addFormValues['name'], $yieldNormal, $yieldLow, $defectRate, $notes,
                $contactName, $phone, $address, $pickupNote,
            ]);

            header('Location: gardens.php?success=add_garden');
            exit;
        } catch (PDOException $e) {
            $addErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- แก้ไขข้อมูลสวน ----
if ($formType === 'edit_garden') {
    $editGardenId = isset($_POST['garden_id']) && ctype_digit($_POST['garden_id']) ? (int) $_POST['garden_id'] : null;
    $editFormValues['name'] = trim($_POST['name'] ?? '');
    $editFormValues['avg_daily_yield_normal'] = trim($_POST['avg_daily_yield_normal'] ?? '');
    $editFormValues['avg_daily_yield_low'] = trim($_POST['avg_daily_yield_low'] ?? '');
    $editFormValues['expected_defect_rate'] = trim($_POST['expected_defect_rate'] ?? '');
    $editFormValues['notes'] = trim($_POST['notes'] ?? '');
    $editFormValues['contact_name'] = trim($_POST['contact_name'] ?? '');
    $editFormValues['phone'] = trim($_POST['phone'] ?? '');
    $editFormValues['address'] = trim($_POST['address'] ?? '');
    $editFormValues['pickup_note'] = trim($_POST['pickup_note'] ?? '');
    $editFormValues['confirm_duplicate'] = ($_POST['confirm_duplicate'] ?? '') === '1' ? '1' : '';

    if ($editGardenId === null) {
        $editErrors[] = 'ไม่พบสวนที่จะแก้ไข';
    }
    if ($editFormValues['name'] === '') {
        $editErrors[] = 'กรุณากรอกชื่อสวน';
    }

    $yieldNormal = validateOptionalNonNegativeDecimal($editFormValues['avg_daily_yield_normal'], 'ผลผลิตเฉลี่ย/วัน ช่วงดก', $editErrors);
    $yieldLow = validateOptionalNonNegativeDecimal($editFormValues['avg_daily_yield_low'], 'ผลผลิตเฉลี่ย/วัน ช่วงขาดคอ', $editErrors);
    $defectRate = validateOptionalNonNegativeDecimal($editFormValues['expected_defect_rate'], 'อัตราของเสีย', $editErrors);
    $notes = $editFormValues['notes'] !== '' ? $editFormValues['notes'] : null;
    $contactName = $editFormValues['contact_name'] !== '' ? $editFormValues['contact_name'] : null;
    $phone = $editFormValues['phone'] !== '' ? $editFormValues['phone'] : null;
    $address = $editFormValues['address'] !== '' ? $editFormValues['address'] : null;
    $pickupNote = $editFormValues['pickup_note'] !== '' ? $editFormValues['pickup_note'] : null;

    if (empty($editErrors) && $editFormValues['confirm_duplicate'] !== '1') {
        $dupCheck = $pdo->prepare('SELECT COUNT(*) FROM gardens WHERE name = ? AND id != ?');
        $dupCheck->execute([$editFormValues['name'], $editGardenId]);
        if ((int) $dupCheck->fetchColumn() > 0) {
            $editDuplicateWarning = 'มีชื่อสวน "' . $editFormValues['name'] . '" อยู่แล้วในระบบ '
                . 'ถ้าต้องการบันทึกซ้ำจริงๆ ให้ติ๊กยืนยันด้านล่างแล้วกดบันทึกอีกครั้ง';
        }
    }

    if (empty($editErrors) && $editDuplicateWarning === null) {
        try {
            $update = $pdo->prepare(
                'UPDATE gardens SET name = ?, avg_daily_yield_normal = ?, avg_daily_yield_low = ?,
                    expected_defect_rate = ?, notes = ?, contact_name = ?, phone = ?, address = ?, pickup_note = ?
                 WHERE id = ?'
            );
            $update->execute([
                $editFormValues['name'], $yieldNormal, $yieldLow, $defectRate, $notes,
                $contactName, $phone, $address, $pickupNote, $editGardenId,
            ]);

            header('Location: gardens.php?edit=' . $editGardenId . '&success=edit_garden');
            exit;
        } catch (PDOException $e) {
            $editErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- เพิ่มชื่อเรียกอื่น ----
if ($formType === 'add_alias') {
    $aliasGardenId = isset($_POST['garden_id']) && ctype_digit($_POST['garden_id']) ? (int) $_POST['garden_id'] : null;
    $aliasName = trim($_POST['alias_name'] ?? '');

    if ($aliasGardenId === null) {
        $aliasErrors[] = 'ไม่พบสวนที่จะเพิ่มชื่อเรียกอื่น';
    }
    if ($aliasName === '') {
        $aliasErrors[] = 'กรุณากรอกชื่อเรียกอื่น';
    }

    if (empty($aliasErrors)) {
        try {
            $insert = $pdo->prepare('INSERT INTO garden_aliases (garden_id, alias_name) VALUES (?, ?)');
            $insert->execute([$aliasGardenId, $aliasName]);

            header('Location: gardens.php?edit=' . $aliasGardenId . '&success=add_alias');
            exit;
        } catch (PDOException $e) {
            $aliasErrors[] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }

    $editGardenId = $aliasGardenId;
}

// ---- ลบชื่อเรียกอื่น ----
if ($formType === 'delete_alias') {
    $aliasId = isset($_POST['alias_id']) && ctype_digit($_POST['alias_id']) ? (int) $_POST['alias_id'] : null;
    $deleteGardenId = isset($_POST['garden_id']) && ctype_digit($_POST['garden_id']) ? (int) $_POST['garden_id'] : null;

    if ($aliasId === null || $deleteGardenId === null) {
        $aliasErrors[] = 'ไม่พบชื่อเรียกอื่นที่จะลบ';
    } else {
        try {
            $delete = $pdo->prepare('DELETE FROM garden_aliases WHERE id = ? AND garden_id = ?');
            $delete->execute([$aliasId, $deleteGardenId]);

            header('Location: gardens.php?edit=' . $deleteGardenId . '&success=delete_alias');
            exit;
        } catch (PDOException $e) {
            $aliasErrors[] = 'เกิดข้อผิดพลาดขณะลบข้อมูล: ' . $e->getMessage();
        }
    }

    $editGardenId = $deleteGardenId;
}

// ---- โหมดแก้ไข: อ่าน id จาก URL ถ้ายังไม่ได้ตั้งจากการ POST ด้านบน ----
if ($editGardenId === null && isset($_GET['edit']) && ctype_digit($_GET['edit'])) {
    $editGardenId = (int) $_GET['edit'];
}

// เติมค่าฟอร์มแก้ไขจากฐานข้อมูล ยกเว้นตอนที่เพิ่ง submit ฟอร์มแก้ไขแล้ว
// error (กรณีนั้นให้โชว์ค่าที่ผู้ใช้เพิ่งกรอกไว้แทน ไม่ทับ)
if ($editGardenId !== null && $formType !== 'edit_garden') {
    $gardenStmt = $pdo->prepare('SELECT * FROM gardens WHERE id = ?');
    $gardenStmt->execute([$editGardenId]);
    $gardenRow = $gardenStmt->fetch();

    if ($gardenRow === false) {
        $editGardenId = null;
    } else {
        $editFormValues['name'] = $gardenRow['name'];
        $editFormValues['avg_daily_yield_normal'] = $gardenRow['avg_daily_yield_normal'] !== null ? (string) $gardenRow['avg_daily_yield_normal'] : '';
        $editFormValues['avg_daily_yield_low'] = $gardenRow['avg_daily_yield_low'] !== null ? (string) $gardenRow['avg_daily_yield_low'] : '';
        $editFormValues['expected_defect_rate'] = $gardenRow['expected_defect_rate'] !== null ? (string) $gardenRow['expected_defect_rate'] : '';
        $editFormValues['notes'] = $gardenRow['notes'] ?? '';
        $editFormValues['contact_name'] = $gardenRow['contact_name'] ?? '';
        $editFormValues['phone'] = $gardenRow['phone'] ?? '';
        $editFormValues['address'] = $gardenRow['address'] ?? '';
        $editFormValues['pickup_note'] = $gardenRow['pickup_note'] ?? '';
    }
}

$editAliases = [];
if ($editGardenId !== null) {
    $aliasStmt = $pdo->prepare('SELECT id, alias_name FROM garden_aliases WHERE garden_id = ? ORDER BY alias_name ASC');
    $aliasStmt->execute([$editGardenId]);
    $editAliases = $aliasStmt->fetchAll();
}

// ---- ข้อความยืนยันหลัง redirect ----
$successMessages = [
    'add_garden' => 'เพิ่มสวนใหม่เรียบร้อยแล้ว',
    'edit_garden' => 'บันทึกการแก้ไขข้อมูลสวนเรียบร้อยแล้ว',
    'add_alias' => 'เพิ่มชื่อเรียกอื่นเรียบร้อยแล้ว',
    'delete_alias' => 'ลบชื่อเรียกอื่นเรียบร้อยแล้ว',
];

$successMessage = $successMessages[$_GET['success'] ?? ''] ?? null;

// ---- รายชื่อสวนทั้งหมด พร้อมชื่อเรียกอื่นต่อกันด้วย comma ----
$gardensStmt = $pdo->query(
    "SELECT g.id, g.name, g.avg_daily_yield_normal, g.avg_daily_yield_low, g.expected_defect_rate, g.notes,
        g.contact_name, g.phone, g.address, g.pickup_note,
        GROUP_CONCAT(ga.alias_name ORDER BY ga.alias_name SEPARATOR ', ') AS alias_names
     FROM gardens g
     LEFT JOIN garden_aliases ga ON ga.garden_id = g.id
     GROUP BY g.id, g.name, g.avg_daily_yield_normal, g.avg_daily_yield_low, g.expected_defect_rate, g.notes,
        g.contact_name, g.phone, g.address, g.pickup_note
     ORDER BY g.name ASC"
);
$gardens = $gardensStmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">จัดการสวน</h1>
    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>
    <?php if (!empty($aliasErrors)): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($aliasErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">เพิ่มสวนใหม่</h2>

    <?php if (!empty($addErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($addErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($addDuplicateWarning): ?>
        <p class="alert alert-warning"><?= htmlspecialchars($addDuplicateWarning) ?></p>
    <?php endif; ?>

    <form method="post" action="gardens.php">
        <input type="hidden" name="form_type" value="add_garden">
        <div class="form-group">
            <label for="add_name">ชื่อสวน</label>
            <input type="text" id="add_name" name="name"
                   value="<?= htmlspecialchars($addFormValues['name']) ?>" required>
        </div>
        <div class="form-group">
            <label for="add_yield_normal">ผลผลิตเฉลี่ย/วัน ช่วงดก (ลูก) — ไม่บังคับ</label>
            <input type="number" id="add_yield_normal" name="avg_daily_yield_normal" min="0" step="0.1"
                   value="<?= htmlspecialchars($addFormValues['avg_daily_yield_normal']) ?>">
        </div>
        <div class="form-group">
            <label for="add_yield_low">ผลผลิตเฉลี่ย/วัน ช่วงขาดคอ (ลูก) — ไม่บังคับ</label>
            <input type="number" id="add_yield_low" name="avg_daily_yield_low" min="0" step="0.1"
                   value="<?= htmlspecialchars($addFormValues['avg_daily_yield_low']) ?>">
        </div>
        <div class="form-group">
            <label for="add_defect_rate">อัตราของเสียโดยประมาณ (%) — ไม่บังคับ</label>
            <input type="number" id="add_defect_rate" name="expected_defect_rate" min="0" step="0.01"
                   value="<?= htmlspecialchars($addFormValues['expected_defect_rate']) ?>">
        </div>
        <div class="form-group">
            <label for="add_notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="add_notes" name="notes"><?= htmlspecialchars($addFormValues['notes']) ?></textarea>
        </div>
        <div class="form-group">
            <label for="add_contact_name">ชื่อผู้ติดต่อ — ไม่บังคับ</label>
            <input type="text" id="add_contact_name" name="contact_name"
                   value="<?= htmlspecialchars($addFormValues['contact_name']) ?>">
        </div>
        <div class="form-group">
            <label for="add_phone">เบอร์โทร — ไม่บังคับ</label>
            <input type="text" id="add_phone" name="phone" placeholder="เช่น 081-234-5678, 089-999-0000"
                   value="<?= htmlspecialchars($addFormValues['phone']) ?>">
        </div>
        <div class="form-group">
            <label for="add_address">ที่อยู่ — ไม่บังคับ</label>
            <textarea id="add_address" name="address"><?= htmlspecialchars($addFormValues['address']) ?></textarea>
        </div>
        <div class="form-group">
            <label for="add_pickup_note">วิธีไปรับ/จุดสังเกต — ไม่บังคับ</label>
            <textarea id="add_pickup_note" name="pickup_note"><?= htmlspecialchars($addFormValues['pickup_note']) ?></textarea>
        </div>
        <?php if ($addDuplicateWarning): ?>
        <div class="form-group checkbox-group">
            <input type="checkbox" id="add_confirm_duplicate" name="confirm_duplicate" value="1">
            <label for="add_confirm_duplicate" style="margin:0;">ยืนยันว่าต้องการเพิ่มสวนนี้ แม้ชื่อซ้ำกับที่มีอยู่แล้ว</label>
        </div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">เพิ่มสวน</button>
    </form>
</div>

<?php if ($editGardenId !== null): ?>
<div class="card">
    <h2 class="section-title">แก้ไขข้อมูลสวน</h2>

    <?php if (!empty($editErrors)): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($editErrors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($editDuplicateWarning): ?>
        <p class="alert alert-warning"><?= htmlspecialchars($editDuplicateWarning) ?></p>
    <?php endif; ?>

    <form method="post" action="gardens.php">
        <input type="hidden" name="form_type" value="edit_garden">
        <input type="hidden" name="garden_id" value="<?= (int) $editGardenId ?>">
        <div class="form-group">
            <label for="edit_name">ชื่อสวน</label>
            <input type="text" id="edit_name" name="name"
                   value="<?= htmlspecialchars($editFormValues['name']) ?>" required>
        </div>
        <div class="form-group">
            <label for="edit_yield_normal">ผลผลิตเฉลี่ย/วัน ช่วงดก (ลูก) — ไม่บังคับ</label>
            <input type="number" id="edit_yield_normal" name="avg_daily_yield_normal" min="0" step="0.1"
                   value="<?= htmlspecialchars($editFormValues['avg_daily_yield_normal']) ?>">
        </div>
        <div class="form-group">
            <label for="edit_yield_low">ผลผลิตเฉลี่ย/วัน ช่วงขาดคอ (ลูก) — ไม่บังคับ</label>
            <input type="number" id="edit_yield_low" name="avg_daily_yield_low" min="0" step="0.1"
                   value="<?= htmlspecialchars($editFormValues['avg_daily_yield_low']) ?>">
        </div>
        <div class="form-group">
            <label for="edit_defect_rate">อัตราของเสียโดยประมาณ (%) — ไม่บังคับ</label>
            <input type="number" id="edit_defect_rate" name="expected_defect_rate" min="0" step="0.01"
                   value="<?= htmlspecialchars($editFormValues['expected_defect_rate']) ?>">
        </div>
        <div class="form-group">
            <label for="edit_notes">หมายเหตุ — ไม่บังคับ</label>
            <textarea id="edit_notes" name="notes"><?= htmlspecialchars($editFormValues['notes']) ?></textarea>
        </div>
        <div class="form-group">
            <label for="edit_contact_name">ชื่อผู้ติดต่อ — ไม่บังคับ</label>
            <input type="text" id="edit_contact_name" name="contact_name"
                   value="<?= htmlspecialchars($editFormValues['contact_name']) ?>">
        </div>
        <div class="form-group">
            <label for="edit_phone">เบอร์โทร — ไม่บังคับ</label>
            <input type="text" id="edit_phone" name="phone" placeholder="เช่น 081-234-5678, 089-999-0000"
                   value="<?= htmlspecialchars($editFormValues['phone']) ?>">
        </div>
        <div class="form-group">
            <label for="edit_address">ที่อยู่ — ไม่บังคับ</label>
            <textarea id="edit_address" name="address"><?= htmlspecialchars($editFormValues['address']) ?></textarea>
        </div>
        <div class="form-group">
            <label for="edit_pickup_note">วิธีไปรับ/จุดสังเกต — ไม่บังคับ</label>
            <textarea id="edit_pickup_note" name="pickup_note"><?= htmlspecialchars($editFormValues['pickup_note']) ?></textarea>
        </div>
        <?php if ($editDuplicateWarning): ?>
        <div class="form-group checkbox-group">
            <input type="checkbox" id="edit_confirm_duplicate" name="confirm_duplicate" value="1">
            <label for="edit_confirm_duplicate" style="margin:0;">ยืนยันว่าต้องการบันทึกชื่อนี้ แม้ซ้ำกับที่มีอยู่แล้ว</label>
        </div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">บันทึกการแก้ไข</button>
    </form>

    <h2 class="section-title">ชื่อเรียกอื่น</h2>
    <?php if (empty($editAliases)): ?>
        <p>ยังไม่มีชื่อเรียกอื่นสำหรับสวนนี้</p>
    <?php else: ?>
        <ul class="alias-list">
            <?php foreach ($editAliases as $alias): ?>
            <li class="alias-item">
                <span><?= htmlspecialchars($alias['alias_name']) ?></span>
                <form method="post" action="gardens.php"
                      onsubmit="return confirm('ยืนยันลบชื่อเรียกอื่น &quot;<?= htmlspecialchars($alias['alias_name'], ENT_QUOTES) ?>&quot; ใช่หรือไม่?');">
                    <input type="hidden" name="form_type" value="delete_alias">
                    <input type="hidden" name="garden_id" value="<?= (int) $editGardenId ?>">
                    <input type="hidden" name="alias_id" value="<?= (int) $alias['id'] ?>">
                    <button type="submit" class="btn btn-danger">ลบ</button>
                </form>
            </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form method="post" action="gardens.php">
        <input type="hidden" name="form_type" value="add_alias">
        <input type="hidden" name="garden_id" value="<?= (int) $editGardenId ?>">
        <div class="form-group">
            <label for="alias_name">เพิ่มชื่อเรียกอื่น</label>
            <input type="text" id="alias_name" name="alias_name" placeholder="เช่น ป้าคิด, พี่เสก">
        </div>
        <button type="submit" class="btn btn-secondary">เพิ่มชื่อเรียกอื่น</button>
    </form>

    <p style="margin-top:16px;"><a href="gardens.php" class="btn btn-secondary">ยกเลิก / ปิดฟอร์มแก้ไข</a></p>
</div>
<?php endif; ?>

<div class="card">
    <h2 class="section-title">
        รายชื่อสวนทั้งหมด
        <span class="badge-count"><?= count($gardens) ?> สวน</span>
    </h2>
    <?php if (empty($gardens)): ?>
        <p>ยังไม่มีข้อมูลสวนในระบบ</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>ชื่อสวน</th>
                    <th>ชื่อเรียกอื่น</th>
                    <th>ผู้ติดต่อ</th>
                    <th>เบอร์โทร</th>
                    <th>ผลผลิต ช่วงดก</th>
                    <th>ผลผลิต ช่วงขาดคอ</th>
                    <th>อัตราของเสีย (%)</th>
                    <th>หมายเหตุ</th>
                    <th></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($gardens as $garden): ?>
                <tr>
                    <td><?= htmlspecialchars($garden['name']) ?></td>
                    <td><?= htmlspecialchars($garden['alias_names'] ?? '-') ?></td>
                    <td><?= $garden['contact_name'] !== null && $garden['contact_name'] !== '' ? htmlspecialchars($garden['contact_name']) : '-' ?></td>
                    <td>
                        <?php if ($garden['phone'] !== null && $garden['phone'] !== ''): ?>
                            <a href="tel:<?= htmlspecialchars(phoneTelHref($garden['phone'])) ?>"><?= htmlspecialchars($garden['phone']) ?></a>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td><?= $garden['avg_daily_yield_normal'] !== null ? htmlspecialchars($garden['avg_daily_yield_normal']) : '-' ?></td>
                    <td><?= $garden['avg_daily_yield_low'] !== null ? htmlspecialchars($garden['avg_daily_yield_low']) : '-' ?></td>
                    <td><?= $garden['expected_defect_rate'] !== null ? htmlspecialchars($garden['expected_defect_rate']) : '-' ?></td>
                    <td><?= $garden['notes'] !== null && $garden['notes'] !== '' ? htmlspecialchars($garden['notes']) : '-' ?></td>
                    <td>
                        <details>
                            <summary>รายละเอียด</summary>
                            <p><strong>ที่อยู่:</strong><br>
                                <?= $garden['address'] !== null && $garden['address'] !== '' ? nl2br(htmlspecialchars($garden['address'])) : '-' ?>
                            </p>
                            <p><strong>วิธีไปรับ/จุดสังเกต:</strong><br>
                                <?= $garden['pickup_note'] !== null && $garden['pickup_note'] !== '' ? nl2br(htmlspecialchars($garden['pickup_note'])) : '-' ?>
                            </p>
                        </details>
                    </td>
                    <td><a href="gardens.php?edit=<?= (int) $garden['id'] ?>" class="btn btn-secondary">แก้ไข</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
