<?php
/**
 * public/sales.php
 * ----------------------------------------------------------
 * บันทึกการขาย 4 กลุ่มที่มีจังหวะเดียวกัน คือ "ขาย + จ่ายเงินทันที"
 * (เปลือก, กะลา, มะพร้าวทั้งลูก, เนื้อแห้ง+ผิว) — ต่างจากยอดน้ำ+เนื้อขาวที่ต้อง
 * รอสรุปยอดทีหลัง (ดู weekly_settlements)
 * แต่ละกลุ่มเป็นฟอร์มอิสระ ไม่ผูกกัน เหมือน processing-log.php
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'การขาย';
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
 * ใช้กับช่องจำนวนที่ "ห้ามว่าง ห้ามติดลบ" (truck_count, quantity)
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
 * validateRequiredNonNegativeDecimal()
 * ใช้กับช่องน้ำหนักที่ "ห้ามว่าง ห้ามติดลบ" แต่เป็นทศนิยมได้ (weight_kg)
 */
function validateRequiredNonNegativeDecimal(string $raw, string $label, array &$errors): ?float
{
    $raw = trim($raw);
    if ($raw === '') {
        $errors[] = "กรุณากรอก{$label}";
        return null;
    }
    if (!is_numeric($raw) || (float) $raw < 0) {
        $errors[] = "{$label}ต้องเป็นตัวเลขไม่ติดลบ";
        return null;
    }
    return (float) $raw;
}

/**
 * validateOptionalNonNegativeDecimal()
 * ใช้กับช่องที่ไม่บังคับกรอก — ว่าง -> null (ไม่ error), มีค่า -> ต้องไม่ติดลบ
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
 * เหมือนไฟล์ daily-log.php / processing-log.php — หาแถว production_days
 * ของวันที่กำหนด ถ้ายังไม่มีให้สร้างใหม่ ถ้ามีแล้วคืน id เดิม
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

$saleTypeLabels = [
    'husk' => 'เปลือก',
    'shell' => 'กะลา',
    'whole_coconut' => 'มะพร้าวทั้งลูก',
    'dried_meat_skin' => 'เนื้อแห้ง+ผิว',
];

$errors = [
    'husk' => [],
    'shell' => [],
    'whole_coconut' => [],
    'dried_meat_skin' => [],
];

$formValues = [
    'husk' => [
        'sale_date' => $today,
        'truck_count' => '1',
        'price_per_truck' => '500.00',
    ],
    'shell' => [
        'sale_date' => $today,
        'weight_kg' => '',
        'price_per_kg' => '4.70',
    ],
    'whole_coconut' => [
        'sale_date' => $today,
        'quantity' => '',
        'price_per_unit' => '8.00',
    ],
    'dried_meat_skin' => [
        'sale_date' => $today,
        'dried_meat_kg' => '',
        'dried_meat_price_per_kg' => '',
        'skin_kg' => '',
        'skin_price_per_kg' => '',
    ],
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

// ---- 1) เปลือก ----
if ($formType === 'husk') {
    $saleDate = trim($_POST['sale_date'] ?? '');
    $formValues['husk']['sale_date'] = $saleDate !== '' ? $saleDate : $today;
    $formValues['husk']['truck_count'] = trim($_POST['truck_count'] ?? '');
    $formValues['husk']['price_per_truck'] = trim($_POST['price_per_truck'] ?? '');

    if (!isValidDate($formValues['husk']['sale_date'])) {
        $errors['husk'][] = 'วันที่ไม่ถูกต้อง';
    }

    $truckCount = validateNonNegativeInt($formValues['husk']['truck_count'], 'จำนวนคันรถ', $errors['husk']);

    $priceRaw = $formValues['husk']['price_per_truck'];
    if ($priceRaw === '') {
        $pricePerTruck = 500.00;
    } elseif (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
        $errors['husk'][] = 'ราคาต่อคันต้องเป็นตัวเลขไม่ติดลบ';
        $pricePerTruck = 500.00;
    } else {
        $pricePerTruck = (float) $priceRaw;
    }

    if (empty($errors['husk'])) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO husk_sales (sale_date, truck_count, price_per_truck) VALUES (?, ?, ?)'
            );
            $insert->execute([$formValues['husk']['sale_date'], $truckCount, $pricePerTruck]);

            $amount = $truckCount * $pricePerTruck;
            header('Location: sales.php?success=husk&amount=' . urlencode(number_format($amount, 2, '.', '')));
            exit;
        } catch (PDOException $e) {
            $errors['husk'][] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- 2) กะลา ----
if ($formType === 'shell') {
    $saleDate = trim($_POST['sale_date'] ?? '');
    $formValues['shell']['sale_date'] = $saleDate !== '' ? $saleDate : $today;
    $formValues['shell']['weight_kg'] = trim($_POST['weight_kg'] ?? '');
    $formValues['shell']['price_per_kg'] = trim($_POST['price_per_kg'] ?? '');

    if (!isValidDate($formValues['shell']['sale_date'])) {
        $errors['shell'][] = 'วันที่ไม่ถูกต้อง';
    }

    $weightKg = validateRequiredNonNegativeDecimal($formValues['shell']['weight_kg'], 'น้ำหนักกะลา', $errors['shell']);

    $priceRaw = $formValues['shell']['price_per_kg'];
    if ($priceRaw === '') {
        $pricePerKg = 4.70;
    } elseif (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
        $errors['shell'][] = 'ราคาต่อกิโลกรัมต้องเป็นตัวเลขไม่ติดลบ';
        $pricePerKg = 4.70;
    } else {
        $pricePerKg = (float) $priceRaw;
    }

    if (empty($errors['shell'])) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO shell_sales (sale_date, weight_kg, price_per_kg) VALUES (?, ?, ?)'
            );
            $insert->execute([$formValues['shell']['sale_date'], $weightKg, $pricePerKg]);

            $amount = $weightKg * $pricePerKg;
            header('Location: sales.php?success=shell&amount=' . urlencode(number_format($amount, 2, '.', '')));
            exit;
        } catch (PDOException $e) {
            $errors['shell'][] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- 3) มะพร้าวทั้งลูก ----
if ($formType === 'whole_coconut') {
    $saleDate = trim($_POST['sale_date'] ?? '');
    $formValues['whole_coconut']['sale_date'] = $saleDate !== '' ? $saleDate : $today;
    $formValues['whole_coconut']['quantity'] = trim($_POST['quantity'] ?? '');
    $formValues['whole_coconut']['price_per_unit'] = trim($_POST['price_per_unit'] ?? '');

    if (!isValidDate($formValues['whole_coconut']['sale_date'])) {
        $errors['whole_coconut'][] = 'วันที่ไม่ถูกต้อง';
    }

    $quantity = validateNonNegativeInt($formValues['whole_coconut']['quantity'], 'จำนวนลูก', $errors['whole_coconut']);

    $priceRaw = $formValues['whole_coconut']['price_per_unit'];
    if ($priceRaw === '') {
        $pricePerUnit = 8.00;
    } elseif (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
        $errors['whole_coconut'][] = 'ราคาต่อลูกต้องเป็นตัวเลขไม่ติดลบ';
        $pricePerUnit = 8.00;
    } else {
        $pricePerUnit = (float) $priceRaw;
    }

    if (empty($errors['whole_coconut'])) {
        try {
            $pdo->beginTransaction();
            $productionDayId = findOrCreateProductionDay($pdo, $formValues['whole_coconut']['sale_date']);

            $insert = $pdo->prepare(
                'INSERT INTO whole_coconut_sales (production_day_id, quantity, price_per_unit) VALUES (?, ?, ?)'
            );
            $insert->execute([$productionDayId, $quantity, $pricePerUnit]);

            $pdo->commit();

            $amount = $quantity * $pricePerUnit;
            header('Location: sales.php?success=whole_coconut&amount=' . urlencode(number_format($amount, 2, '.', '')));
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors['whole_coconut'][] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- 4) เนื้อแห้ง + ผิว ----
if ($formType === 'dried_meat_skin') {
    $saleDate = trim($_POST['sale_date'] ?? '');
    $formValues['dried_meat_skin']['sale_date'] = $saleDate !== '' ? $saleDate : $today;
    $formValues['dried_meat_skin']['dried_meat_kg'] = trim($_POST['dried_meat_kg'] ?? '');
    $formValues['dried_meat_skin']['dried_meat_price_per_kg'] = trim($_POST['dried_meat_price_per_kg'] ?? '');
    $formValues['dried_meat_skin']['skin_kg'] = trim($_POST['skin_kg'] ?? '');
    $formValues['dried_meat_skin']['skin_price_per_kg'] = trim($_POST['skin_price_per_kg'] ?? '');

    if (!isValidDate($formValues['dried_meat_skin']['sale_date'])) {
        $errors['dried_meat_skin'][] = 'วันที่ไม่ถูกต้อง';
    }

    $driedMeatKg = validateOptionalNonNegativeDecimal(
        $formValues['dried_meat_skin']['dried_meat_kg'], 'น้ำหนักเนื้อแห้ง', $errors['dried_meat_skin']
    );
    $driedMeatPrice = validateOptionalNonNegativeDecimal(
        $formValues['dried_meat_skin']['dried_meat_price_per_kg'], 'ราคาต่อกก. เนื้อแห้ง', $errors['dried_meat_skin']
    );
    $skinKg = validateOptionalNonNegativeDecimal(
        $formValues['dried_meat_skin']['skin_kg'], 'น้ำหนักผิว', $errors['dried_meat_skin']
    );
    $skinPrice = validateOptionalNonNegativeDecimal(
        $formValues['dried_meat_skin']['skin_price_per_kg'], 'ราคาต่อกก. ผิว', $errors['dried_meat_skin']
    );

    if (empty($errors['dried_meat_skin'])) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO dried_meat_skin_sales
                    (sale_date, dried_meat_kg, dried_meat_price_per_kg, skin_kg, skin_price_per_kg)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $formValues['dried_meat_skin']['sale_date'],
                $driedMeatKg,
                $driedMeatPrice,
                $skinKg,
                $skinPrice,
            ]);

            $amount = ($driedMeatKg !== null && $driedMeatPrice !== null ? $driedMeatKg * $driedMeatPrice : 0)
                + ($skinKg !== null && $skinPrice !== null ? $skinKg * $skinPrice : 0);
            header('Location: sales.php?success=dried_meat_skin&amount=' . urlencode(number_format($amount, 2, '.', '')));
            exit;
        } catch (PDOException $e) {
            $errors['dried_meat_skin'][] = 'เกิดข้อผิดพลาดขณะบันทึกข้อมูล: ' . $e->getMessage();
        }
    }
}

// ---- ข้อความยืนยันหลัง redirect ----
$successMessage = null;
$successType = $_GET['success'] ?? '';
if (isset($saleTypeLabels[$successType])) {
    $amountRaw = $_GET['amount'] ?? '';
    $successMessage = 'บันทึกการขาย' . $saleTypeLabels[$successType] . 'เรียบร้อยแล้ว';
    if (is_numeric($amountRaw)) {
        $successMessage .= ' — ยอดขาย ' . number_format((float) $amountRaw, 2) . ' บาท';
    }
}

// ---- ประวัติการขายรวม 4 ประเภท ของ 7 วันล่าสุด ----
$weekStart = date('Y-m-d', strtotime('-6 days'));
$historyRows = [];

$huskStmt = $pdo->prepare(
    'SELECT sale_date, truck_count, price_per_truck FROM husk_sales
     WHERE sale_date >= ? ORDER BY sale_date DESC'
);
$huskStmt->execute([$weekStart]);
foreach ($huskStmt->fetchAll() as $row) {
    $historyRows[] = [
        'sale_date' => $row['sale_date'],
        'type_label' => 'เปลือก',
        'description' => (int) $row['truck_count'] . ' คัน x ' . number_format((float) $row['price_per_truck'], 2) . ' บาท/คัน',
        'amount' => $row['truck_count'] * $row['price_per_truck'],
    ];
}

$shellStmt = $pdo->prepare(
    'SELECT sale_date, weight_kg, price_per_kg FROM shell_sales
     WHERE sale_date >= ? ORDER BY sale_date DESC'
);
$shellStmt->execute([$weekStart]);
foreach ($shellStmt->fetchAll() as $row) {
    $historyRows[] = [
        'sale_date' => $row['sale_date'],
        'type_label' => 'กะลา',
        'description' => number_format((float) $row['weight_kg'], 2) . ' กก. x ' . number_format((float) $row['price_per_kg'], 2) . ' บาท/กก.',
        'amount' => $row['weight_kg'] * $row['price_per_kg'],
    ];
}

$wholeCoconutStmt = $pdo->prepare(
    'SELECT pd.work_date AS sale_date, wcs.quantity, wcs.price_per_unit
     FROM whole_coconut_sales wcs
     JOIN production_days pd ON pd.id = wcs.production_day_id
     WHERE pd.work_date >= ?
     ORDER BY pd.work_date DESC'
);
$wholeCoconutStmt->execute([$weekStart]);
foreach ($wholeCoconutStmt->fetchAll() as $row) {
    $historyRows[] = [
        'sale_date' => $row['sale_date'],
        'type_label' => 'มะพร้าวทั้งลูก',
        'description' => (int) $row['quantity'] . ' ลูก x ' . number_format((float) $row['price_per_unit'], 2) . ' บาท/ลูก',
        'amount' => $row['quantity'] * $row['price_per_unit'],
    ];
}

$driedMeatSkinStmt = $pdo->prepare(
    'SELECT sale_date, dried_meat_kg, dried_meat_price_per_kg, skin_kg, skin_price_per_kg
     FROM dried_meat_skin_sales WHERE sale_date >= ? ORDER BY sale_date DESC'
);
$driedMeatSkinStmt->execute([$weekStart]);
foreach ($driedMeatSkinStmt->fetchAll() as $row) {
    $parts = [];
    $amount = 0;

    if ($row['dried_meat_kg'] !== null) {
        $parts[] = 'เนื้อแห้ง ' . number_format((float) $row['dried_meat_kg'], 2) . ' กก.'
            . ($row['dried_meat_price_per_kg'] !== null ? ' x ' . number_format((float) $row['dried_meat_price_per_kg'], 2) : '');
        if ($row['dried_meat_price_per_kg'] !== null) {
            $amount += $row['dried_meat_kg'] * $row['dried_meat_price_per_kg'];
        }
    }
    if ($row['skin_kg'] !== null) {
        $parts[] = 'ผิว ' . number_format((float) $row['skin_kg'], 2) . ' กก.'
            . ($row['skin_price_per_kg'] !== null ? ' x ' . number_format((float) $row['skin_price_per_kg'], 2) : '');
        if ($row['skin_price_per_kg'] !== null) {
            $amount += $row['skin_kg'] * $row['skin_price_per_kg'];
        }
    }

    $historyRows[] = [
        'sale_date' => $row['sale_date'],
        'type_label' => 'เนื้อแห้ง+ผิว',
        'description' => $parts ? implode(', ', $parts) : '-',
        'amount' => $amount,
    ];
}

usort($historyRows, function (array $a, array $b): int {
    return strcmp($b['sale_date'], $a['sale_date']);
});

require_once __DIR__ . '/../includes/header.php';
?>

<div class="card">
    <h1 class="section-title">การขาย</h1>
    <p class="form-hint">บันทึกการขายที่ขาย+รับเงินทันที ไม่ต้องรอสรุปยอดทีหลัง</p>

    <?php if ($successMessage): ?>
        <p class="alert alert-success">✓ <?= htmlspecialchars($successMessage) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">1) เปลือก</h2>

    <?php if (!empty($errors['husk'])): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($errors['husk'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="sales.php">
        <input type="hidden" name="form_type" value="husk">
        <div class="form-group">
            <label for="husk_sale_date">วันที่ขาย</label>
            <input type="date" id="husk_sale_date" name="sale_date"
                   value="<?= htmlspecialchars($formValues['husk']['sale_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="truck_count">จำนวนคันรถ</label>
            <input type="number" id="truck_count" name="truck_count" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['husk']['truck_count']) ?>" required>
        </div>
        <div class="form-group">
            <label for="price_per_truck">ราคาต่อคัน (บาท) — ไม่บังคับแก้ไข</label>
            <input type="number" id="price_per_truck" name="price_per_truck" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['husk']['price_per_truck']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 500.00 บาท/คัน ถ้าไม่แก้ไขจะใช้ค่านี้</p>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกการขายเปลือก</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">2) กะลา</h2>

    <?php if (!empty($errors['shell'])): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($errors['shell'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="sales.php">
        <input type="hidden" name="form_type" value="shell">
        <div class="form-group">
            <label for="shell_sale_date">วันที่ขาย</label>
            <input type="date" id="shell_sale_date" name="sale_date"
                   value="<?= htmlspecialchars($formValues['shell']['sale_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="weight_kg">น้ำหนัก (กก.)</label>
            <input type="number" id="weight_kg" name="weight_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['shell']['weight_kg']) ?>" required>
        </div>
        <div class="form-group">
            <label for="price_per_kg">ราคาต่อกก. (บาท)</label>
            <input type="number" id="price_per_kg" name="price_per_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['shell']['price_per_kg']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 4.70 บาท/กก. แก้ไขได้</p>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกการขายกะลา</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">3) มะพร้าวทั้งลูก</h2>

    <?php if (!empty($errors['whole_coconut'])): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($errors['whole_coconut'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="sales.php">
        <input type="hidden" name="form_type" value="whole_coconut">
        <div class="form-group">
            <label for="whole_sale_date">วันที่ขาย</label>
            <input type="date" id="whole_sale_date" name="sale_date"
                   value="<?= htmlspecialchars($formValues['whole_coconut']['sale_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="quantity">จำนวนลูก</label>
            <input type="number" id="quantity" name="quantity" min="0" step="1" inputmode="numeric"
                   value="<?= htmlspecialchars($formValues['whole_coconut']['quantity']) ?>" required>
        </div>
        <div class="form-group">
            <label for="price_per_unit">ราคาต่อลูก (บาท)</label>
            <input type="number" id="price_per_unit" name="price_per_unit" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['whole_coconut']['price_per_unit']) ?>">
            <p class="form-hint">ค่าเริ่มต้น 8.00 บาท/ลูก แก้ไขได้</p>
        </div>
        <button type="submit" class="btn btn-primary">บันทึกการขายมะพร้าวทั้งลูก</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">4) เนื้อแห้ง + ผิว</h2>

    <?php if (!empty($errors['dried_meat_skin'])): ?>
        <div class="alert alert-error">
            กรุณาแก้ไขก่อนบันทึก
            <ul>
                <?php foreach ($errors['dried_meat_skin'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="sales.php">
        <input type="hidden" name="form_type" value="dried_meat_skin">
        <div class="form-group">
            <label for="dms_sale_date">วันที่ขาย</label>
            <input type="date" id="dms_sale_date" name="sale_date"
                   value="<?= htmlspecialchars($formValues['dried_meat_skin']['sale_date']) ?>" required>
        </div>
        <div class="form-group">
            <label for="dried_meat_kg">เนื้อแห้ง (กก.) — ไม่บังคับ</label>
            <input type="number" id="dried_meat_kg" name="dried_meat_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['dried_meat_skin']['dried_meat_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="dried_meat_price_per_kg">ราคาต่อกก. เนื้อแห้ง (บาท) — ไม่บังคับ</label>
            <input type="number" id="dried_meat_price_per_kg" name="dried_meat_price_per_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['dried_meat_skin']['dried_meat_price_per_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="skin_kg">ผิว (กก.) — ไม่บังคับ</label>
            <input type="number" id="skin_kg" name="skin_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['dried_meat_skin']['skin_kg']) ?>">
        </div>
        <div class="form-group">
            <label for="skin_price_per_kg">ราคาต่อกก. ผิว (บาท) — ไม่บังคับ</label>
            <input type="number" id="skin_price_per_kg" name="skin_price_per_kg" min="0" step="0.01"
                   value="<?= htmlspecialchars($formValues['dried_meat_skin']['skin_price_per_kg']) ?>">
        </div>
        <button type="submit" class="btn btn-primary">บันทึกการขายเนื้อแห้ง/ผิว</button>
    </form>
</div>

<div class="card">
    <h2 class="section-title">
        ประวัติการขาย 7 วันล่าสุด
        <span class="badge-count"><?= count($historyRows) ?> รายการ</span>
    </h2>
    <?php if (empty($historyRows)): ?>
        <p>ยังไม่มีการขายใน 7 วันที่ผ่านมา</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>วันที่</th><th>ประเภท</th><th>รายละเอียด</th><th>ยอดขาย (บาท)</th></tr>
            </thead>
            <tbody>
                <?php foreach ($historyRows as $row): ?>
                <tr>
                    <td><?= htmlspecialchars($row['sale_date']) ?></td>
                    <td><?= htmlspecialchars($row['type_label']) ?></td>
                    <td><?= htmlspecialchars($row['description']) ?></td>
                    <td><?= number_format((float) $row['amount'], 2) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
