<?php
/**
 * database/seed_demo_data.php
 * ----------------------------------------------------------
 * สคริปต์สร้างข้อมูลตัวอย่าง (demo data) ให้ระบบ DSS ล๊งโชคอุดมทรัพย์
 * ช่วงข้อมูล 2026-04-01 ถึง 2026-06-30 — ใช้ครั้งเดียวจบ รันผ่าน CLI เท่านั้น:
 *
 *     php database/seed_demo_data.php
 *
 * อยู่นอก public/ โดยตั้งใจ เพื่อไม่ให้เปิดผ่าน URL ได้ (และมีตัวกัน
 * PHP_SAPI ด้านล่างซ้ำอีกชั้นเผื่อมีการย้ายไฟล์ผิดที่)
 *
 * ทั้งสคริปต์อยู่ใน transaction เดียว — error กลางทางแล้ว rollback หมด
 * ถ้าเคยรันไปแล้ว (มี production_days ในช่วงนี้) สคริปต์จะหยุดก่อนแตะข้อมูล
 * ----------------------------------------------------------
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Bangkok');

const RANGE_START = '2026-04-01';
const RANGE_END = '2026-06-30';

// ---------------------------------------------------------------
// ฟังก์ชันช่วยสุ่ม/วันที่
// ---------------------------------------------------------------

/** สุ่มทศนิยม $decimals ตำแหน่งในช่วง [$min, $max] */
function randFloat(float $min, float $max, int $decimals): float
{
    $scale = 10 ** $decimals;
    return mt_rand((int) round($min * $scale), (int) round($max * $scale)) / $scale;
}

/** คืน true ด้วยความน่าจะเป็น $percent % */
function chance(int $percent): bool
{
    return mt_rand(1, 100) <= $percent;
}

function addDays(DateTimeImmutable $date, int $days): DateTimeImmutable
{
    return $date->modify(($days >= 0 ? '+' : '') . $days . ' days');
}

/** เตรียม + รัน query ที่ SELECT แล้วคืนทุกแถว (ใช้ prepared statement ทุก query ตามข้อกำหนด) */
function fetchAllPrepared(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * pickWorkingDayOnOrAfter()
 * หาวันทำงานแรกที่ตรงหรือหลัง $target (ใช้กับการขายที่กำหนดจากรอบ "ทุก N วัน"
 * เพื่อให้วันขายไม่ไปตกวันเสาร์/สัปดาห์ที่หยุด) — ไม่พบคืน null
 *
 * @param string[] $workDates วันทำงานเรียงจากเก่าไปใหม่ (Y-m-d)
 */
function pickWorkingDayOnOrAfter(array $workDates, string $target): ?string
{
    foreach ($workDates as $date) {
        if ($date >= $target) {
            return $date;
        }
    }
    return null;
}

// ---------------------------------------------------------------
// เริ่มทำงาน
// ---------------------------------------------------------------

$counts = [
    'gardens (อัปเดต)' => 0,
    'production_days' => 0,
    'peeling_logs' => 0,
    'sorting_logs' => 0,
    'whole_coconut_sales' => 0,
    'cracking_logs' => 0,
    'staining_logs' => 0,
    'garden_deliveries' => 0,
    'husk_sales' => 0,
    'shell_sales' => 0,
    'dried_meat_skin_sales' => 0,
    'weekly_price_quotes' => 0,
    'weekly_settlements' => 0,
    'expenses' => 0,
];
$committed = false;

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    fwrite(STDERR, 'เชื่อมต่อฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

try {
    // กันรันซ้ำ: ถ้ามีวันทำงานในช่วงนี้อยู่แล้ว แปลว่าเคย seed ไปแล้ว (หรือมีข้อมูลจริง)
    $existing = fetchAllPrepared(
        $pdo,
        'SELECT COUNT(*) AS c FROM production_days WHERE work_date BETWEEN ? AND ?',
        [RANGE_START, RANGE_END]
    );
    if ((int) $existing[0]['c'] > 0) {
        echo 'พบ production_days ในช่วง ' . RANGE_START . ' ถึง ' . RANGE_END
            . ' อยู่แล้ว — หยุดทำงาน ไม่แก้ไขข้อมูลใดๆ' . PHP_EOL;
        exit(1);
    }

    $allGardenIds = array_map('intval', array_column(
        fetchAllPrepared($pdo, 'SELECT id FROM gardens ORDER BY id'),
        'id'
    ));
    if (empty($allGardenIds)) {
        throw new RuntimeException('ไม่มีข้อมูลสวนใน gardens — สคริปต์นี้ไม่สร้างสวนใหม่');
    }

    $pdo->beginTransaction();

    // ===========================================================
    // ขั้นที่ 1: อัปเดตข้อมูลสวนที่ยังว่าง (แก้ของจริง ไม่สร้างสวนใหม่)
    // เลือกเฉพาะแถวที่ทั้ง 3 ค่าเป็น NULL — แถวที่มีค่าอยู่บางส่วนแล้วไม่แตะ
    // ===========================================================
    $emptyGardens = array_map('intval', array_column(fetchAllPrepared(
        $pdo,
        'SELECT id FROM gardens
         WHERE avg_daily_yield_normal IS NULL
           AND avg_daily_yield_low IS NULL
           AND expected_defect_rate IS NULL
         ORDER BY id'
    ), 'id'));

    // สุ่มเลือก 70% ของสวน (ปัดเป็นจำนวนเต็ม) ให้ได้ 6.00 พอดี ที่เหลือสุ่ม 4.0-9.0
    shuffle($emptyGardens);
    $fixedDefectCount = (int) round(count($emptyGardens) * 0.70);
    $fixedDefectIds = array_flip(array_slice($emptyGardens, 0, $fixedDefectCount));

    $updateGarden = $pdo->prepare(
        'UPDATE gardens
         SET avg_daily_yield_normal = ?, avg_daily_yield_low = ?, expected_defect_rate = ?
         WHERE id = ?'
    );
    foreach ($emptyGardens as $gardenId) {
        $yieldNormal = randFloat(10, 20, 1);
        // low ต้องน้อยกว่า normal ของแถวเดียวกันเสมอ (กรณี normal = 10.0 ให้ low สูงสุด 9.9)
        $yieldLow = randFloat(5, min(10.0, $yieldNormal - 0.1), 1);
        $defectRate = isset($fixedDefectIds[$gardenId]) ? 6.00 : randFloat(4, 9, 1);

        $updateGarden->execute([$yieldNormal, $yieldLow, $defectRate, $gardenId]);
        $counts['gardens (อัปเดต)']++;
    }

    // ===========================================================
    // ขั้นที่ 2: วันทำงาน + ข้อมูลการผลิตรายวัน
    // สัปดาห์เริ่มวันอาทิตย์ — นับเฉพาะสัปดาห์ที่วันอาทิตย์อยู่ในช่วงข้อมูล
    // (1-4 เม.ย. เป็นสัปดาห์ที่เริ่มก่อนช่วงจึงข้าม) วันที่เกิน 30 มิ.ย. ตัดทิ้ง
    // ===========================================================
    $rangeStart = new DateTimeImmutable(RANGE_START);
    $rangeEnd = new DateTimeImmutable(RANGE_END);

    $firstSunday = $rangeStart;
    while ((int) $firstSunday->format('w') !== 0) {
        $firstSunday = addDays($firstSunday, 1);
    }

    $insertDay = $pdo->prepare('INSERT INTO production_days (work_date, is_working_day) VALUES (?, TRUE)');
    $insertPeeling = $pdo->prepare(
        'INSERT INTO peeling_logs (production_day_id, coconuts_peeled, wage_rate_per_coconut) VALUES (?, ?, 0.80)'
    );
    $insertSorting = $pdo->prepare(
        'INSERT INTO sorting_logs (production_day_id, sell_whole_count, process_count) VALUES (?, ?, ?)'
    );
    $insertWholeSale = $pdo->prepare(
        'INSERT INTO whole_coconut_sales (production_day_id, quantity, price_per_unit) VALUES (?, ?, ?)'
    );
    $insertCracking = $pdo->prepare(
        'INSERT INTO cracking_logs (production_day_id, coconuts_cracked, waste_level) VALUES (?, ?, ?)'
    );
    $insertStaining = $pdo->prepare(
        'INSERT INTO staining_logs (production_day_id, source_day_id, meat_kg, skin_kg_estimate, dried_meat_waste_kg)
         VALUES (?, ?, ?, ?, ?)'
    );

    $weeks = [];      // สัปดาห์ที่ทำงาน: ['index','sunday','monday','saturday','number']
    $workDates = [];  // วันทำงานทั้งหมดเรียงตามเวลา (Y-m-d) ใช้ในขั้นที่ 3-4
    $weekNumber = 0;

    for ($sunday = $firstSunday; $sunday <= $rangeEnd; $sunday = addDays($sunday, 7)) {
        $weekNumber++;

        // 75% ที่สัปดาห์นี้ทำงาน ไม่ทำงาน = ข้ามทั้งสัปดาห์
        if (!chance(75)) {
            continue;
        }

        $weeks[] = [
            'number' => $weekNumber, // ลำดับสัปดาห์ในช่วงข้อมูล (นับรวมสัปดาห์ที่หยุด)
            'sunday' => $sunday->format('Y-m-d'),
            'monday' => addDays($sunday, 1)->format('Y-m-d'),
            'saturday' => addDays($sunday, 6)->format('Y-m-d'),
        ];

        $previousDay = null; // ข้อมูลวันทำงานก่อนหน้าในสัปดาห์เดียวกัน (สำหรับ staining)

        // อาทิตย์-ศุกร์ (offset 0-5) ข้ามเสาร์เสมอ
        for ($offset = 0; $offset <= 5; $offset++) {
            $date = addDays($sunday, $offset);
            if ($date > $rangeEnd) {
                break;
            }
            $dateStr = $date->format('Y-m-d');
            $isSunday = $offset === 0;

            // วันอาทิตย์ค่าเฉลี่ยสูงกว่าเล็กน้อย (มะพร้าวสดเข้าวันแรก)
            $peeled = $isSunday ? mt_rand(350, 900) : mt_rand(250, 850);

            // ขายทั้งลูก 30-45% ที่เหลือแปรรูป รวมกันต้องเท่ากับที่ปลอกได้พอดี
            $sellWhole = (int) round($peeled * mt_rand(30, 45) / 100);
            $process = $peeled - $sellWhole;

            if ($isSunday) {
                $wasteLevel = chance(60) ? 'high' : 'normal';
            } else {
                $roll = mt_rand(1, 100);
                $wasteLevel = $roll <= 60 ? 'low' : ($roll <= 90 ? 'normal' : 'none');
            }

            $insertDay->execute([$dateStr]);
            $dayId = (int) $pdo->lastInsertId();
            $counts['production_days']++;

            $insertPeeling->execute([$dayId, $peeled]);
            $counts['peeling_logs']++;

            $insertSorting->execute([$dayId, $sellWhole, $process]);
            $counts['sorting_logs']++;

            if ($sellWhole > 0) {
                $insertWholeSale->execute([$dayId, $sellWhole, randFloat(7.50, 8.50, 2)]);
                $counts['whole_coconut_sales']++;
            }

            // จำนวนที่เฉาะ = จำนวนที่คัดไปแปรรูปของวันเดียวกัน
            $insertCracking->execute([$dayId, $process, $wasteLevel]);
            $counts['cracking_logs']++;

            // สี = ผลจากมะพร้าวที่เฉาะเมื่อวาน (จ-ศ) วันอาทิตย์ไม่มีของค้างจึงไม่สี
            if (!$isSunday && $previousDay !== null) {
                $meatKg = round($previousDay['cracked'] * randFloat(0.12, 0.18, 4), 2);
                $skinKg = round($meatKg * randFloat(0.25, 0.35, 4), 2);
                $driedMeatWasteKg = chance(60) ? randFloat(0, 3, 2) : null;

                $insertStaining->execute([$dayId, $previousDay['id'], $meatKg, $skinKg, $driedMeatWasteKg]);
                $counts['staining_logs']++;
            }

            $previousDay = ['id' => $dayId, 'cracked' => $process];
            $workDates[] = $dateStr;
        }
    }

    if (empty($workDates)) {
        throw new RuntimeException('สุ่มแล้วไม่มีสัปดาห์ทำงานเลยในช่วงข้อมูล — รันใหม่อีกครั้ง');
    }

    // ===========================================================
    // ขั้นที่ 3: การรับมะพร้าวจากสวน (15-20 รายการ กระจายทั้งช่วง)
    // แบ่งวันทำงานทั้งหมดเป็น N ช่วงเท่าๆ กัน แล้วสุ่มวันจากแต่ละช่วง
    // ===========================================================
    $insertDelivery = $pdo->prepare(
        'INSERT INTO garden_deliveries
            (garden_id, delivery_date, tree_count, tree_labor_rate,
             coconut_count, coconut_price_rate, coconut_carry_rate)
         VALUES (?, ?, ?, 20.00, ?, 3.00, 1.00)'
    );

    $deliveryTarget = min(mt_rand(15, 20), count($workDates));
    $deliveryDates = [];
    $totalWorkDays = count($workDates);
    for ($i = 0; $i < $deliveryTarget; $i++) {
        $from = (int) floor($i * $totalWorkDays / $deliveryTarget);
        $to = (int) floor(($i + 1) * $totalWorkDays / $deliveryTarget) - 1;
        $deliveryDate = $workDates[mt_rand($from, max($from, $to))];

        $insertDelivery->execute([
            $allGardenIds[array_rand($allGardenIds)],
            $deliveryDate,
            mt_rand(15, 50),
            mt_rand(200, 700),
        ]);
        $counts['garden_deliveries']++;
        $deliveryDates[$deliveryDate] = true; // 1 วันที่ = 1 รายการค่าน้ำมัน แม้ไปรับ 2 สวนในวันเดียว
    }

    // ===========================================================
    // ขั้นที่ 4: เปลือก กะลา เนื้อแห้ง+ผิว (ผู้ซื้อจ่ายทันที)
    // ===========================================================
    $insertHusk = $pdo->prepare(
        'INSERT INTO husk_sales (sale_date, truck_count, price_per_truck) VALUES (?, ?, 500.00)'
    );
    $insertShell = $pdo->prepare(
        'INSERT INTO shell_sales (sale_date, weight_kg, price_per_kg) VALUES (?, ?, ?)'
    );
    $insertDriedMeatSkin = $pdo->prepare(
        'INSERT INTO dried_meat_skin_sales
            (sale_date, dried_meat_kg, dried_meat_price_per_kg, skin_kg, skin_price_per_kg)
         VALUES (?, ?, ?, ?, ?)'
    );

    // เปลือก: ทุก 10-12 "วันที่มีวันทำงาน" (นับตามลำดับวันทำงาน ไม่นับวันที่หยุด)
    for ($i = mt_rand(10, 12) - 1; $i < count($workDates); $i += mt_rand(10, 12)) {
        $insertHusk->execute([$workDates[$i], mt_rand(1, 3)]);
        $counts['husk_sales']++;
    }

    // กะลา / เนื้อแห้ง+ผิว: ทุก 12-16 วันตามปฏิทิน (schema ระบุ ~ทุก 2 สัปดาห์)
    // ถ้าวันที่คำนวณได้ไม่ใช่วันทำงาน เลื่อนไปวันทำงานถัดไป
    $nextTarget = addDays($rangeStart, mt_rand(0, 12));
    while ($nextTarget <= $rangeEnd) {
        $saleDate = pickWorkingDayOnOrAfter($workDates, $nextTarget->format('Y-m-d'));
        if ($saleDate !== null) {
            $insertShell->execute([$saleDate, randFloat(60, 150, 2), randFloat(4.50, 5.00, 2)]);
            $counts['shell_sales']++;
        }
        $nextTarget = addDays($nextTarget, mt_rand(12, 16));
    }

    $nextTarget = addDays($rangeStart, mt_rand(0, 12));
    while ($nextTarget <= $rangeEnd) {
        $saleDate = pickWorkingDayOnOrAfter($workDates, $nextTarget->format('Y-m-d'));
        if ($saleDate !== null) {
            $insertDriedMeatSkin->execute([
                $saleDate,
                randFloat(15, 30, 2), randFloat(12, 16, 2),
                randFloat(20, 40, 2), randFloat(8, 12, 2),
            ]);
            $counts['dried_meat_skin_sales']++;
        }
        $nextTarget = addDays($nextTarget, mt_rand(12, 16));
    }

    // ===========================================================
    // ขั้นที่ 5: น้ำ+เนื้อขาวรายสัปดาห์ (ทุกสัปดาห์ที่ทำงาน)
    // 2 สัปดาห์ทำงานสุดท้ายเป็น 'pending' ที่เหลือ 'confirmed'
    // ===========================================================
    $insertQuote = $pdo->prepare(
        'INSERT INTO weekly_price_quotes (week_start_date, water_price_per_bag, meat_price_per_kg) VALUES (?, ?, ?)'
    );
    $insertSettlement = $pdo->prepare(
        'INSERT INTO weekly_settlements
            (week_start_date, week_end_date, water_bags, water_revenue, meat_kg, meat_revenue, payment_status)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );

    $lastWeekIndex = count($weeks) - 1;
    foreach ($weeks as $index => $week) {
        $waterPrice = randFloat(90, 110, 2);
        $meatPrice = randFloat(8, 12, 2);
        $insertQuote->execute([$week['sunday'], $waterPrice, $meatPrice]);
        $counts['weekly_price_quotes']++;

        // ยอดจริงใช้ราคาใกล้เคียงที่แจ้งไว้ (บวกลบไม่เกิน ~3%)
        $waterBags = mt_rand(30, 60);
        $waterRevenue = round($waterBags * $waterPrice * randFloat(0.97, 1.03, 3), 2);
        $meatKg = randFloat(40, 90, 2);
        $meatRevenue = round($meatKg * $meatPrice * randFloat(0.97, 1.03, 3), 2);
        $status = $index >= $lastWeekIndex - 1 ? 'pending' : 'confirmed';

        $insertSettlement->execute([
            $week['sunday'], $week['saturday'],
            $waterBags, $waterRevenue, $meatKg, $meatRevenue, $status,
        ]);
        $counts['weekly_settlements']++;
    }

    // ===========================================================
    // ขั้นที่ 6: ค่าใช้จ่าย
    // ===========================================================
    $insertExpense = $pdo->prepare('INSERT INTO expenses (expense_date, category, amount) VALUES (?, ?, ?)');

    // น้ำแข็ง: ทุกสัปดาห์ที่ทำงาน วันจันทร์
    foreach ($weeks as $week) {
        $insertExpense->execute([$week['monday'], 'ice', mt_rand(240, 280)]);
        $counts['expenses']++;
    }

    // น้ำมัน: ทุกวันที่ไปรับมะพร้าวจากสวน
    foreach (array_keys($deliveryDates) as $deliveryDate) {
        $insertExpense->execute([$deliveryDate, 'fuel', mt_rand(40, 60)]);
        $counts['expenses']++;
    }

    // ถุงน้ำ: ทุก 3-4 สัปดาห์ (นับตามปฏิทิน ซื้อในสัปดาห์ทำงานที่ใกล้ที่สุด วันจันทร์)
    $weekIndexByNumber = [];
    foreach ($weeks as $index => $week) {
        $weekIndexByNumber[$week['number']] = $index;
    }
    $targetWeekNumber = mt_rand(1, 3);
    while (true) {
        $matchedNumber = null;
        foreach ($weekIndexByNumber as $number => $unused) {
            if ($number >= $targetWeekNumber) {
                $matchedNumber = $number;
                break;
            }
        }
        if ($matchedNumber === null) {
            break;
        }
        $insertExpense->execute([$weeks[$weekIndexByNumber[$matchedNumber]]['monday'], 'bag', 480.00]);
        $counts['expenses']++;
        $targetWeekNumber = $matchedNumber + mt_rand(3, 4);
    }

    $pdo->commit();
    $committed = true;
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'เกิดข้อผิดพลาด: ' . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, 'ROLLBACK แล้ว — ไม่มีข้อมูลถูกเปลี่ยนแปลง' . PHP_EOL);
    exit(1);
}

// ---------------------------------------------------------------
// สรุปผล
// ---------------------------------------------------------------
echo '=== สรุปจำนวนแถวที่สร้าง ===' . PHP_EOL;
foreach ($counts as $table => $count) {
    echo $table . ': ' . $count . ' แถว' . PHP_EOL;
}
echo PHP_EOL . ($committed ? 'commit สำเร็จ' : 'commit ไม่สำเร็จ') . PHP_EOL;
