<?php
/**
 * database/seed_simulation.php
 * ----------------------------------------------------------
 * สคริปต์จำลองข้อมูลธุรกิจ "ล๊งโชคอุดมทรัพย์" ต่อเนื่อง 24 เดือน
 * ช่วง 2024-10-01 ถึง 2026-09-30 — ใช้ครั้งเดียว/ล้างแล้วสร้างใหม่ รันผ่าน CLI เท่านั้น:
 *
 *     php database/seed_simulation.php            (สร้างใหม่ ถ้ายังไม่มีข้อมูล)
 *     php database/seed_simulation.php --reset     (ล้าง 13 ตารางก่อน แล้วค่อยสร้างใหม่)
 *
 * อยู่นอก public/ โดยตั้งใจ เพื่อไม่ให้เปิดผ่าน URL ได้ (และมีตัวกัน
 * PHP_SAPI ด้านล่างซ้ำอีกชั้นเผื่อมีการย้ายไฟล์ผิดที่)
 *
 * แนวคิดหลัก: ตัวเลขทุกตารางคำนวณ "ต่อกันเป็นสายเดียว" ไหลจาก
 * ต้น -> ลูกที่รับ -> ปลอก -> คัด(ขายทั้งลูก/เฉาะ) -> เฉาะ(ดี/เสีย) ->
 * สี(เนื้อขาว/ผิว/เนื้อแห้ง) -> ยอดขายรายสัปดาห์/สะสม -> ค่าใช้จ่ายที่ผูกกับ
 * ปริมาณงานจริง ไม่มีการสุ่มตัวเลขของตารางใดตารางหนึ่งแบบลอยๆอิสระจากตารางอื่น
 *
 * ทั้งสคริปต์ (รวมขั้นตอนล้างข้อมูลถ้ามี --reset) อยู่ใน transaction เดียว
 * ผิดพลาดกลางทางแล้ว rollback ทั้งหมด ไม่มีข้อมูลเพี้ยนครึ่งๆกลางๆ
 * ----------------------------------------------------------
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Bangkok');

// ขอบเขตข้อมูลจำลอง (ตามที่กำหนด — ไม่ใช่ค่าจากเจ้าของธุรกิจ แค่กรอบเวลาของงานนี้)
const RANGE_START = '2024-10-01';
const RANGE_END = '2026-09-30';

// seed คงที่สำหรับ mt_rand ทั้งสคริปต์ — เพื่อให้รันซ้ำแล้วได้ข้อมูลชุดเดิมทุกครั้ง
// (เป็นค่ากำหนดของสคริปต์ ไม่ใช่ข้อมูลจริงจากธุรกิจ)
const SIMULATION_RNG_SEED = 20241001;

// ============================================================
// ค่าคงที่จากเจ้าของธุรกิจ (ราคา/ต้นทุน/ปริมาณจริง)
// ============================================================

// --- ต้นทุนขาเข้า (garden_deliveries) ---
const TREE_LABOR_RATE_PER_TREE = 20.00;          // ค่าแรงคนขึ้น บาท/ต้น
const COCONUT_PURCHASE_RATE_PER_UNIT = 3.00;     // ค่าซื้อ บาท/ลูก
const COCONUT_CARRY_RATE_PER_UNIT = 1.00;        // ค่าขน บาท/ลูก

// --- ค่าแรงปลอก (peeling_logs) ---
const PEELING_WAGE_RATE_PER_COCONUT = 0.80;      // คนปลอก บาท/ลูก

// --- ขายทั้งลูก (whole_coconut_sales) ---
const WHOLE_COCONUT_PRICE = 8.00;                // บาท/ลูก คงที่

// --- เปลือก (husk_sales) ---
const HUSK_PRICE_PER_TRUCK = 500.00;             // บาท/คัน คงที่
const HUSK_TRUCKS_PER_SALE = 2;                  // ขายครั้งละ 2 คัน
const HUSK_SALE_THRESHOLD_COCONUTS = 12500;      // ขายทุกครั้งที่ปลอกสะสมครบ (ลูก)

// --- กะลา (shell_sales) ---
const SHELL_KG_PER_CRACKED_COCONUT = 0.11;       // กะลา กก./ลูกที่เฉาะ
const SHELL_PRICE_MIN = 4.50;                    // บาท/กก.
const SHELL_PRICE_MAX = 4.90;                    // บาท/กก.
const SHELL_SALE_WEIGHT_MIN = 550.0;             // ขายครั้งละ (กก.) ต่ำสุด
const SHELL_SALE_WEIGHT_MAX = 600.0;             // ขายครั้งละ (กก.) สูงสุด

// --- น้ำ/เนื้อขาวรายสัปดาห์ (weekly_price_quotes / weekly_settlements) ---
const WATER_PRICE_PEAK_MIN = 90.0;               // บาท/ถุง ช่วงดก
const WATER_PRICE_PEAK_MAX = 110.0;              // บาท/ถุง ช่วงดก
const MEAT_PRICE_PEAK_MIN = 8.0;                 // บาท/กก. ช่วงดก
const MEAT_PRICE_PEAK_MAX = 12.0;                // บาท/กก. ช่วงดก
const WEEKLY_PRICE_MAX_CHANGE_RATIO = 0.05;      // ราคาสัปดาห์นี้ขยับจากสัปดาห์ก่อนไม่เกิน 5%

// --- เนื้อแห้ง + ผิว (dried_meat_skin_sales) ---
const SKIN_RATIO_OF_MEAT = 0.037;                // ผิว = 3.7% ของน้ำหนักเนื้อขาว (ขายครั้งละ ~50-60 กก. ทุก 2 สัปดาห์)
const DRIED_MEAT_KG_PER_WASTED_COCONUT = 0.025;  // เนื้อแห้ง (กก.) = จำนวนลูกเสีย x 0.025 (ขายครั้งละ ~5-6 กก.)
const DRIED_MEAT_MIN_SALE_KG = 2.0;              // ยอดสะสมน้อยกว่านี้ตอนขาย -> เนื้อแห้งครั้งนั้น NULL ยกยอดไปครั้งถัดไป
const DRIED_MEAT_PRICE_MIN = 13.0;               // บาท/กก.
const DRIED_MEAT_PRICE_MAX = 15.0;               // บาท/กก.
const SKIN_PRICE_MIN = 9.0;                      // บาท/กก.
const SKIN_PRICE_MAX = 11.0;                     // บาท/กก.

// --- ค่าใช้จ่าย (expenses) ---
const FUEL_COST_MIN = 40;                        // บาท/วันที่ไปรับ
const FUEL_COST_MAX = 60;                        // บาท/วันที่ไปรับ
const ICE_COST_PER_WORKING_WEEK = 260.00;        // บาท/สัปดาห์ที่ทำงาน (ค่าคงที่ ไม่ใช่ช่วง)
const WATER_BAG_PACK_PRICE = 480.00;              // บาท/แพ็ค
const WATER_BAG_PACK_SIZE = 135;                  // ใบ/แพ็ค

// --- ปริมาณช่วงดก (ใช้คุมอัตราการผลิต/สุ่มรายวัน) ---
const TREES_PER_DAY_MIN = 36;                     // ต้น/วัน (สุ่ม 36-48 เฉลี่ย 42)
const TREES_PER_DAY_MAX = 48;
const YIELD_PEAK_PER_TREE = 15.0;                 // ลูก/ต้น ช่วงมะพร้าวดก
const DELIVERY_DAYS_PER_WORKING_WEEK = 5;         // อาทิตย์-พฤหัส (ศุกร์ไม่รับ/ไม่ปลอก มีแต่สี)
const WHOLE_SALE_TARGET_PER_WORKING_WEEK = 1200;  // ลูก/สัปดาห์ที่ทำงาน (เพดานบน)
const WHOLE_SALE_FRACTION_CAP = 0.40;             // หรือ 40% ของที่รับทั้งสัปดาห์ — เอาค่าที่น้อยกว่า
// ขนาดลูกมะพร้าวรายสัปดาห์ (จำนวนลูกที่เฉาะ/ถุงน้ำ 1 ถุง) — ลูกใหญ่ 50-60 ลูก/ถุง
// ลูกเล็กเกิน 80 ลูก/ถุง สุ่มรายสัปดาห์ในช่วงนี้ (เฉลี่ยประมาณ 65) ขยับจาก
// สัปดาห์ก่อนไม่เกิน 8 ลูก — ใช้คุมทั้งจำนวนถุงน้ำและเนื้อขาว/ลูกดีเป็นแกนเดียวกัน
const COCONUT_SIZE_RATIO_MIN = 55.0;
const COCONUT_SIZE_RATIO_MAX = 75.0;
const COCONUT_SIZE_MAX_WEEKLY_CHANGE = 8.0;       // ลูก/ถุง ขยับจากสัปดาห์ก่อนไม่เกินนี้
const MEAT_KG_FORMULA_CONSTANT = 26.6;            // เนื้อขาว/ลูกดี (กก.) = ค่านี้ / ขนาดลูกรายสัปดาห์
// ของเสียตอนเฉาะเฉลี่ย 6% สุ่ม 3-9% จริงจากเจ้าของธุรกิจ — แบ่งช่วงย่อยเป็น
// วันอาทิตย์ (สูงกว่า ตามที่กำหนดในสเปก) และวันอื่น เพื่อให้ค่าเฉลี่ยรวมยังอยู่ใน 3-9%
// และสูงกว่าในวันอาทิตย์ตามที่ระบุ (เป็นการ implement ค่าจริงให้ตรงเงื่อนไข ไม่ใช่ค่าสมมติใหม่)
const CRACK_WASTE_RATE_WEEKDAY_MIN = 3.0;
const CRACK_WASTE_RATE_WEEKDAY_MAX = 8.0;
const CRACK_WASTE_RATE_SUNDAY_MIN = 6.0;
const CRACK_WASTE_RATE_SUNDAY_MAX = 9.0;

// ============================================================
// ค่าสมมติ (รอแก้เป็นค่าจริง)
// ============================================================
const YIELD_LOW_PER_TREE = 11.0;                  // ลูก/ต้น ช่วงขาดคอ — ตั้งให้ต้นทุนมะพร้าวช่วงขาดคออยู่ราว 6 บาท/ลูก ตามที่เจ้าของธุรกิจให้ตีไว้
// นิยามเดือน: ดก = พ.ค.-ต.ค., ขาดคอ = พ.ย.-เม.ย. — แต่ให้ "ค่อยๆเปลี่ยน" จริง
// ในเดือนรอยต่อ (เม.ย. ไล่จากขาดคอ(8)->ดก(15) จบที่ 15 ณ ปลายเดือน,
// ต.ค. ไล่จากดก(15)->ขาดคอ(8) จบที่ 8 ณ ปลายเดือน) ไม่กระโดดทันทีข้ามคืน
const SEASON_PEAK_MONTHS_FULL = [5, 6, 7, 8, 9, 10];   // ใช้จัดกลุ่ม "สัปดาห์ช่วงดก" ตอนสรุปผล
const SEASON_LOW_MONTHS_FULL = [11, 12, 1, 2, 3, 4];
const SEASON_RAMP_UP_MONTH = 4;    // เมษายน: ขาดคอ -> ดก
const SEASON_RAMP_DOWN_MONTH = 10; // ตุลาคม: ดก -> ขาดคอ

const WORKING_WEEK_PROB_PEAK = 90; // % สัปดาห์ทำงาน ช่วงดก
const WORKING_WEEK_PROB_LOW = 60;  // % สัปดาห์ทำงาน ช่วงขาดคอ
const LOW_SEASON_PRICE_PREMIUM = 0.05; // ช่วงขาดคอค่ากลางราคาน้ำ/เนื้อขาวสูงกว่าช่วงดก ~5%
const DRIED_MEAT_SKIN_SALE_INTERVAL_WEEKS = 2;    // ขายทุก 2 สัปดาห์ที่ทำงาน
// อัตราการผลิตที่เป็น "ค่าสมมติ/ค่าคงที่" ทุกตัว (ไม่มีช่วงสุ่มของตัวเองอยู่แล้ว)
// ให้คลาดเคลื่อนรายวันเพิ่มอีกไม่เกิน 10% (ตัวที่มีช่วงสุ่มของตัวเองอยู่แล้ว หรือย้ายไป
// เป็นค่าจริงจากเจ้าของธุรกิจแล้ว เช่น จำนวนต้น/วัน, อัตราของเสีย, ขนาดลูกรายสัปดาห์,
// กะลา/ผิว/เนื้อแห้ง ไม่ซ้อนสุ่มอีกชั้น)
const DAILY_RATE_NOISE_MIN = 0.90;
const DAILY_RATE_NOISE_MAX = 1.10;

// รอบการไปรับมะพร้าวจากสวน (ชื่อ=จำนวนวันต่อเนื่อง) ตามที่เจ้าของธุรกิจบอก
// (ฉบับเผยแพร่บน GitHub เปลี่ยนชื่อสวนจริงเป็น "สวนตัวอย่าง" เพื่อความเป็นส่วนตัว)
// ชื่อจะถูกจับคู่กับ gardens.name หรือ garden_aliases.alias_name ที่มีอยู่จริง
// ตอนรันสคริปต์ (ไม่ hardcode ผลจับคู่ไว้ล่วงหน้า เผื่อข้อมูลสวนเปลี่ยน)
const GARDEN_ROTATION_INPUT = [
    ['name' => 'สวนตัวอย่าง 01', 'days' => 2],
    ['name' => 'สวนตัวอย่าง 02', 'days' => 5],
    ['name' => 'สวนตัวอย่าง 03', 'days' => 3],
    ['name' => 'สวนตัวอย่าง 04', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 05', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 06', 'days' => 4],
    ['name' => 'สวนตัวอย่าง 07', 'days' => 7],
    ['name' => 'สวนตัวอย่าง 08', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 09', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 10', 'days' => 4],
    ['name' => 'สวนตัวอย่าง 11', 'days' => 3],
    ['name' => 'สวนตัวอย่าง 12', 'days' => 2],
    ['name' => 'สวนตัวอย่าง 13', 'days' => 2],
    ['name' => 'สวนตัวอย่าง 14', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 15', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 16', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 17', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 18', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 19', 'days' => 4],
    ['name' => 'สวนตัวอย่าง 20', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 21', 'days' => 5],
    ['name' => 'สวนตัวอย่าง 22', 'days' => 2],
    ['name' => 'สวนตัวอย่าง 23', 'days' => 2],
    ['name' => 'สวนตัวอย่าง 24', 'days' => 1],
    ['name' => 'สวนตัวอย่าง 25', 'days' => 6],
];

// ============================================================
// ฟังก์ชันช่วย
// ============================================================

/** สุ่มทศนิยม $decimals ตำแหน่งในช่วง [$min, $max] */
function randFloat(float $min, float $max, int $decimals): float
{
    $scale = 10 ** $decimals;
    return mt_rand((int) round($min * $scale), (int) round($max * $scale)) / $scale;
}

/** คืน true ด้วยความน่าจะเป็น $percent % (0-100) */
function chance(float $percent): bool
{
    return randFloat(0, 100, 3) <= $percent;
}

function addDays(DateTimeImmutable $date, int $days): DateTimeImmutable
{
    return $date->modify(($days >= 0 ? '+' : '') . $days . ' days');
}

/** สัญญาณรบกวนรายวัน ±10% ใช้กับ "อัตรา" ที่เป็นค่าคงที่/ค่าสมมติ (ไม่มีช่วงสุ่มของตัวเอง) */
function dailyNoise(): float
{
    return randFloat(DAILY_RATE_NOISE_MIN, DAILY_RATE_NOISE_MAX, 4);
}

/** เตรียม + รัน query ที่ SELECT แล้วคืนทุกแถว (prepared statement ทุก query) */
function fetchAllPrepared(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * seasonFraction()
 * คืนค่า 0..1 แทน "ความเป็นช่วงดก" ของวันนั้น — 1 = ดกเต็มที่ (พ.ค.-ก.ย.),
 * 0 = ขาดคอเต็มที่ (พ.ย.-มี.ค.), ไล่ระดับขึ้นในเดือน เม.ย. และไล่ระดับลงใน
 * เดือน ต.ค. (ไม่กระโดดข้ามคืนวันสุดท้าย/วันแรกของเดือน) — ใช้เป็นแกนเดียว
 * ควบคุมทั้งอัตราผลผลิต/ต้น, ความน่าจะเป็นสัปดาห์ทำงาน และกรอบราคาน้ำ/เนื้อขาว
 * เพื่อให้ตัวเลขทุกตารางไหลจากแกนเดียวกัน
 */
function seasonFraction(DateTimeImmutable $date): float
{
    $month = (int) $date->format('n');
    if (in_array($month, SEASON_PEAK_MONTHS_FULL, true) && $month !== SEASON_RAMP_DOWN_MONTH) {
        return 1.0;
    }
    if (in_array($month, SEASON_LOW_MONTHS_FULL, true) && $month !== SEASON_RAMP_UP_MONTH) {
        return 0.0;
    }
    $day = (int) $date->format('j');
    $daysInMonth = (int) $date->format('t');
    if ($month === SEASON_RAMP_UP_MONTH) {
        return $day / $daysInMonth; // เม.ย.: 0 -> 1 จบที่ 1 พอดีวันสุดท้าย (ต่อเนื่องกับ พ.ค.)
    }
    // SEASON_RAMP_DOWN_MONTH (ต.ค.): 1 -> 0 จบที่ 0 พอดีวันสุดท้าย (ต่อเนื่องกับ พ.ย.)
    return 1.0 - ($day / $daysInMonth);
}

/** สัปดาห์ถือเป็น "ช่วงดก" เพื่อการจัดกลุ่มตอนสรุปผล ถ้าเดือนของวันอาทิตย์อยู่ใน พ.ค.-ต.ค. */
function isPeakMonthForSummary(DateTimeImmutable $date): bool
{
    return in_array((int) $date->format('n'), SEASON_PEAK_MONTHS_FULL, true);
}

/** ผลผลิต ลูก/ต้น ของวันนั้น (ไล่ระดับตาม seasonFraction) ก่อนคูณสัญญาณรบกวนรายวัน */
function seasonYieldPerTree(DateTimeImmutable $date): float
{
    $fraction = seasonFraction($date);
    return YIELD_LOW_PER_TREE + $fraction * (YIELD_PEAK_PER_TREE - YIELD_LOW_PER_TREE);
}

/** ความน่าจะเป็น (%) ที่สัปดาห์นั้นจะทำงาน ไล่ระดับตาม seasonFraction ของวันอาทิตย์สัปดาห์นั้น */
function workingWeekProbability(DateTimeImmutable $sunday): float
{
    $fraction = seasonFraction($sunday);
    return WORKING_WEEK_PROB_LOW + $fraction * (WORKING_WEEK_PROB_PEAK - WORKING_WEEK_PROB_LOW);
}

/** กรอบราคาต่ำสุด/สูงสุดของสัปดาห์นั้น ไล่ระดับตาม seasonFraction (ขาดคอค่ากลางสูงกว่าดก ~5%) */
function seasonPriceRange(float $fraction, float $peakMin, float $peakMax): array
{
    $lowMin = $peakMin * (1 + LOW_SEASON_PRICE_PREMIUM);
    $lowMax = $peakMax * (1 + LOW_SEASON_PRICE_PREMIUM);
    $min = $lowMin + $fraction * ($peakMin - $lowMin);
    $max = $lowMax + $fraction * ($peakMax - $lowMax);
    return [$min, $max];
}

/**
 * ราคารายสัปดาห์แบบ random walk: ขยับจากสัปดาห์ก่อนไม่เกิน 5% เสมอ (กฎจริง)
 * แต่ค่อยๆลู่เข้าสู่กรอบตามฤดู (ค่าสมมติ) — ถ้ากรอบ 5% กับกรอบฤดูไม่ทับกัน
 * (ช่วงรอยต่อสั้นๆ) ให้ยึดกฎ "ไม่เกิน 5%" เป็นหลัก เพราะเป็นข้อมูลจริง
 */
function nextWeeklyPrice(?float $prevPrice, float $fraction, float $peakMin, float $peakMax): float
{
    [$seasonMin, $seasonMax] = seasonPriceRange($fraction, $peakMin, $peakMax);
    if ($prevPrice === null) {
        return round(randFloat($seasonMin, $seasonMax, 2), 2);
    }
    $maxChange = $prevPrice * WEEKLY_PRICE_MAX_CHANGE_RATIO;
    $low = max($seasonMin, $prevPrice - $maxChange);
    $high = min($seasonMax, $prevPrice + $maxChange);
    if ($low > $high) {
        // กรอบฤดูกับกรอบ ±5% ไม่ทับกัน (รอยต่อฤดู) — ยึด ±5% จากสัปดาห์ก่อนเป็นหลัก
        $low = $prevPrice - $maxChange;
        $high = $prevPrice + $maxChange;
    }
    return round(randFloat($low, $high, 2), 2);
}

/**
 * nextCoconutSizeRatio()
 * ขนาดลูกมะพร้าวของสัปดาห์นี้ (จำนวนลูกที่เฉาะ/ถุงน้ำ 1 ถุง) แบบ random walk
 * ขยับจากสัปดาห์ก่อนไม่เกิน 8 ลูก เสมออยู่ในช่วง 55-75 (จากเจ้าของธุรกิจ)
 */
function nextCoconutSizeRatio(?float $prev): float
{
    if ($prev === null) {
        return round(randFloat(COCONUT_SIZE_RATIO_MIN, COCONUT_SIZE_RATIO_MAX, 1), 1);
    }
    $low = max(COCONUT_SIZE_RATIO_MIN, $prev - COCONUT_SIZE_MAX_WEEKLY_CHANGE);
    $high = min(COCONUT_SIZE_RATIO_MAX, $prev + COCONUT_SIZE_MAX_WEEKLY_CHANGE);
    return round(randFloat($low, $high, 1), 1);
}

/** map อัตราของเสีย (%) เป็นระดับเชิงคุณภาพตาม enum waste_level */
function wasteLevelFromRate(float $ratePercent): string
{
    if ($ratePercent < 4.0) {
        return chance(25) ? 'none' : 'low';
    }
    if ($ratePercent < 6.0) {
        return 'low';
    }
    if ($ratePercent < 7.5) {
        return 'normal';
    }
    return 'high';
}

/**
 * distributeUnevenly()
 * กระจายจำนวน $total ลงช่อง $caps (จำนวนช่อง = count($caps)) แบบไม่เท่ากัน
 * (น้ำหนักสุ่ม) โดยแต่ละช่องห้ามเกิน cap ของตัวเอง คืน array ค่าต่อช่องตามลำดับ
 */
function distributeUnevenly(int $total, array $caps): array
{
    $n = count($caps);
    if ($n === 0 || $total <= 0) {
        return array_fill(0, $n, 0);
    }

    $weights = [];
    for ($i = 0; $i < $n; $i++) {
        $weights[] = mt_rand(1, 100);
    }
    $weightSum = array_sum($weights);

    $alloc = [];
    $running = 0;
    for ($i = 0; $i < $n - 1; $i++) {
        $alloc[$i] = (int) round($total * $weights[$i] / $weightSum);
        $running += $alloc[$i];
    }
    $alloc[$n - 1] = $total - $running;

    // ถ้าช่องสุดท้ายติดลบ (ปัดเศษสะสมเกิน) ให้ลดจากช่องที่ค่ามากที่สุดไปเรื่อยๆ
    $guard = 0;
    while ($alloc[$n - 1] < 0 && $guard < 10000) {
        $maxIdx = 0;
        for ($i = 1; $i < $n - 1; $i++) {
            if ($alloc[$i] > $alloc[$maxIdx]) {
                $maxIdx = $i;
            }
        }
        if ($alloc[$maxIdx] <= 0) {
            break;
        }
        $alloc[$maxIdx]--;
        $alloc[$n - 1]++;
        $guard++;
    }
    for ($i = 0; $i < $n; $i++) {
        $alloc[$i] = max(0, $alloc[$i]);
    }

    // บังคับ cap ต่อช่อง แล้วเอาส่วนเกินไปแจกช่องที่ยังมีที่เหลือ (วนจนหมดหรือไม่มีที่เหลือ)
    $excess = 0;
    for ($i = 0; $i < $n; $i++) {
        if ($alloc[$i] > $caps[$i]) {
            $excess += $alloc[$i] - $caps[$i];
            $alloc[$i] = $caps[$i];
        }
    }
    $guard = 0;
    while ($excess > 0 && $guard < 10000) {
        $movedAny = false;
        for ($i = 0; $i < $n && $excess > 0; $i++) {
            $spare = $caps[$i] - $alloc[$i];
            if ($spare > 0) {
                $take = min($spare, $excess);
                $alloc[$i] += $take;
                $excess -= $take;
                $movedAny = true;
            }
        }
        if (!$movedAny) {
            break; // ความจุรวมไม่พอ (ไม่ควรเกิดขึ้นในข้อมูลจริง เพราะ target น้อยกว่าทั้งสัปดาห์เสมอ)
        }
        $guard++;
    }

    return $alloc;
}

function monthKey(DateTimeImmutable $date): string
{
    return $date->format('Y-m');
}

// ============================================================
// เริ่มทำงาน
// ============================================================

mt_srand(SIMULATION_RNG_SEED);

$resetRequested = in_array('--reset', $argv ?? [], true);

$counts = [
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
$deletedCounts = [];
$committed = false;

// สถิติสำหรับสรุปผลตอนจบ (เก็บสดระหว่างสร้างข้อมูล ไม่ query กลับจาก DB)
$totalReceived = 0;
$totalPeeled = 0;
$totalSoldWhole = 0;
$totalCracked = 0;
$peakWeekReceived = [];
$peakWeekWaterBags = [];
$peakWeekMeatKg = [];
$peakWeekProfit = [];
$lowWeekProfit = [];
$workingWeekCount = 0;
/** @var array<string,array{revenue:float,expense:float}> */
$monthly = [];
$unmatchedRotationNames = [];
$gardensNotInRotation = [];

// ยอดรายรับ/รายจ่ายของ "สัปดาห์ที่ทำงานปัจจุบัน" เท่านั้น — รีเซ็ตเป็น 0 ทุกครั้งที่
// เริ่มสัปดาห์ใหม่ (ดูจุดรีเซ็ตในลูปรายสัปดาห์ด้านล่าง) ใช้คำนวณกำไรเฉลี่ย/สัปดาห์
// แยกช่วงดก/ขาดคอ ตอนสรุปผล
$currentWeekRevenue = 0.0;
$currentWeekExpense = 0.0;

$addMonthlyRevenue = function (string $ym, float $amount) use (&$monthly, &$currentWeekRevenue): void {
    if (!isset($monthly[$ym])) {
        $monthly[$ym] = ['revenue' => 0.0, 'expense' => 0.0];
    }
    $monthly[$ym]['revenue'] += $amount;
    $currentWeekRevenue += $amount;
};
$addMonthlyExpense = function (string $ym, float $amount) use (&$monthly, &$currentWeekExpense): void {
    if (!isset($monthly[$ym])) {
        $monthly[$ym] = ['revenue' => 0.0, 'expense' => 0.0];
    }
    $monthly[$ym]['expense'] += $amount;
    $currentWeekExpense += $amount;
};

try {
    $pdo = getDbConnection();
} catch (PDOException $e) {
    fwrite(STDERR, 'เชื่อมต่อฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

try {
    // กันรันซ้ำ: ถ้ามีข้อมูลใน production_days อยู่แล้ว (ไม่จำกัดช่วงวันที่)
    // ให้หยุดก่อนแตะข้อมูล เว้นแต่รันด้วย --reset
    $existing = fetchAllPrepared($pdo, 'SELECT COUNT(*) AS c FROM production_days');
    $existingCount = (int) $existing[0]['c'];
    if ($existingCount > 0 && !$resetRequested) {
        echo 'พบข้อมูลใน production_days อยู่แล้ว (' . $existingCount . ' แถว) — หยุดทำงาน'
            . ' ไม่แก้ไขข้อมูลใดๆ' . PHP_EOL;
        echo 'ถ้าต้องการล้าง 13 ตารางข้อมูล (ไม่แตะ gardens/garden_aliases) แล้วสร้างใหม่'
            . ' ให้รันซ้ำพร้อม --reset' . PHP_EOL;
        exit(1);
    }

    $gardenRows = fetchAllPrepared($pdo, 'SELECT id, name FROM gardens ORDER BY id');
    if (empty($gardenRows)) {
        throw new RuntimeException('ไม่มีข้อมูลสวนใน gardens — สคริปต์นี้ไม่สร้างสวนใหม่');
    }
    $allGardenIds = array_map('intval', array_column($gardenRows, 'id'));

    $aliasRows = fetchAllPrepared(
        $pdo,
        'SELECT garden_id, alias_name FROM garden_aliases'
    );

    // สร้างตารางจับคู่ "ชื่อ -> garden_id" จาก gardens.name และ garden_aliases.alias_name
    $gardenIdByName = [];
    foreach ($gardenRows as $row) {
        $gardenIdByName[trim($row['name'])] = (int) $row['id'];
    }
    foreach ($aliasRows as $row) {
        $gardenIdByName[trim($row['alias_name'])] = (int) $row['garden_id'];
    }

    // จับคู่รอบรับมะพร้าวตามที่เจ้าของธุรกิจให้มา กับสวนที่มีจริงในฐานข้อมูล
    $rotationEntries = [];
    $matchedGardenIds = [];
    foreach (GARDEN_ROTATION_INPUT as $item) {
        $name = trim($item['name']);
        if (isset($gardenIdByName[$name])) {
            $gardenId = $gardenIdByName[$name];
            $rotationEntries[] = ['garden_id' => $gardenId, 'days' => $item['days'], 'label' => $name];
            $matchedGardenIds[$gardenId] = true;
        } else {
            $unmatchedRotationNames[] = $name;
        }
    }

    // สวนในฐานข้อมูลที่มีจริงแต่ไม่อยู่ในรอบที่ให้มา — ไม่เติมเข้ารอบ (ตามข้อกำหนด)
    // เก็บชื่อไว้รายงานตอนจบสคริปต์เท่านั้น
    $gardenNameById = [];
    foreach ($gardenRows as $row) {
        $gardenNameById[(int) $row['id']] = $row['name'];
    }
    foreach ($allGardenIds as $gardenId) {
        if (!isset($matchedGardenIds[$gardenId])) {
            $gardensNotInRotation[] = $gardenNameById[$gardenId] ?? ('#' . $gardenId);
        }
    }

    if (empty($rotationEntries)) {
        throw new RuntimeException('ไม่สามารถสร้างรอบรับมะพร้าวได้เลย — ตรวจสอบข้อมูลสวน');
    }

    $pdo->beginTransaction();

    // ===========================================================
    // ขั้นที่ 0: --reset ล้าง 13 ตารางข้อมูล (ไม่แตะ gardens/garden_aliases)
    // ลบตารางลูกก่อนตารางแม่ตามลำดับ FOREIGN KEY ให้ชัดเจน (ไม่พึ่ง cascade เงียบๆ)
    // ===========================================================
    if ($resetRequested) {
        $resetOrder = [
            'staining_logs', 'cracking_logs', 'whole_coconut_sales', 'sorting_logs',
            'peeling_logs', 'production_days', 'garden_deliveries', 'husk_sales',
            'shell_sales', 'dried_meat_skin_sales', 'weekly_price_quotes',
            'weekly_settlements', 'expenses',
        ];
        foreach ($resetOrder as $table) {
            $stmt = $pdo->prepare('DELETE FROM `' . $table . '`');
            $stmt->execute();
            $deletedCounts[$table] = $stmt->rowCount();
        }
    }

    // ===========================================================
    // ขั้นที่ 1-11: วนรายสัปดาห์ตั้งแต่วันอาทิตย์แรกในช่วง จนถึง RANGE_END
    // แกนเดียว (seasonFraction) คุมทั้งผลผลิต/ต้น, ความน่าจะเป็นสัปดาห์ทำงาน,
    // และกรอบราคา — ทุกตารางคำนวณต่อจากผลของสัปดาห์ก่อนหน้า/วันก่อนหน้าเท่านั้น
    // ===========================================================
    $rangeStart = new DateTimeImmutable(RANGE_START);
    $rangeEnd = new DateTimeImmutable(RANGE_END);

    $firstSunday = $rangeStart;
    while ((int) $firstSunday->format('w') !== 0) {
        $firstSunday = addDays($firstSunday, 1);
    }

    $insertDay = $pdo->prepare('INSERT INTO production_days (work_date, is_working_day) VALUES (?, TRUE)');
    $insertDelivery = $pdo->prepare(
        'INSERT INTO garden_deliveries
            (garden_id, delivery_date, tree_count, tree_labor_rate,
             coconut_count, coconut_price_rate, coconut_carry_rate)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insertPeeling = $pdo->prepare(
        'INSERT INTO peeling_logs (production_day_id, coconuts_peeled, wage_rate_per_coconut) VALUES (?, ?, ?)'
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
    $insertQuote = $pdo->prepare(
        'INSERT INTO weekly_price_quotes (week_start_date, water_price_per_bag, meat_price_per_kg) VALUES (?, ?, ?)'
    );
    $insertSettlement = $pdo->prepare(
        'INSERT INTO weekly_settlements
            (week_start_date, week_end_date, water_bags, water_revenue, meat_kg, meat_revenue, payment_status)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insertExpense = $pdo->prepare('INSERT INTO expenses (expense_date, category, amount) VALUES (?, ?, ?)');
    $insertHusk = $pdo->prepare(
        'INSERT INTO husk_sales (sale_date, truck_count, price_per_truck) VALUES (?, ?, ?)'
    );
    $insertShell = $pdo->prepare(
        'INSERT INTO shell_sales (sale_date, weight_kg, price_per_kg) VALUES (?, ?, ?)'
    );
    $insertDriedMeatSkin = $pdo->prepare(
        'INSERT INTO dried_meat_skin_sales
            (sale_date, dried_meat_kg, dried_meat_price_per_kg, skin_kg, skin_price_per_kg)
         VALUES (?, ?, ?, ?, ?)'
    );

    // ตัวแปรสถานะที่ไหลข้ามสัปดาห์ (ทำให้ตารางต่างๆ "คำนวณต่อกันเป็นสายเดียว")
    $rotationEntryIndex = 0;
    $rotationDayInEntry = 0;
    $shellAccumKg = 0.0;        // กะลาสะสมรอขาย
    $huskAccumCoconuts = 0;     // ลูกที่ปลอกสะสมรอขายเปลือก
    $waterBagAccum = 0;         // ถุงน้ำที่ใช้สะสมรอซื้อแพ็คใหม่
    $driedMeatAccumKg = 0.0;    // เนื้อแห้งสะสมรอขาย (รอบ 2 สัปดาห์ อาจยกยอดถ้ายังไม่ถึง 2 กก.)
    $skinAccumKg = 0.0;         // ผิวสะสมรอขาย (รอบ 2 สัปดาห์)
    $prevWaterPrice = null;
    $prevMeatPrice = null;
    $prevCoconutSizeRatio = null; // ขนาดลูกของสัปดาห์ก่อน (ลูกที่เฉาะ/ถุงน้ำ) — เดินสายเดียวกับ meat_kg
    $weekSettlementKeys = []; // เก็บ week_start_date ตามลำดับ เพื่อ mark pending 2 สัปดาห์สุดท้ายทีหลัง

    for ($sunday = $firstSunday; $sunday <= $rangeEnd; $sunday = addDays($sunday, 7)) {
        $fraction = seasonFraction($sunday);
        if (!chance(workingWeekProbability($sunday))) {
            continue; // สัปดาห์นี้ไม่ทำงาน — ข้ามทั้งสัปดาห์ ไม่มีแถวใดๆเกิดขึ้น
        }

        $currentWeekRevenue = 0.0;
        $currentWeekExpense = 0.0;

        // ขนาดลูกมะพร้าวของสัปดาห์นี้ — แกนเดียวคุมทั้งจำนวนถุงน้ำและเนื้อขาว/ลูกดี
        $coconutSizeRatio = nextCoconutSizeRatio($prevCoconutSizeRatio);
        $prevCoconutSizeRatio = $coconutSizeRatio;
        $meatKgPerGoodCoconut = MEAT_KG_FORMULA_CONSTANT / $coconutSizeRatio;

        // -------------------------------------------------------
        // 1) รับมะพร้าว + ปลอก (อาทิตย์-พฤหัส offset 0-4 — ศุกร์ไม่รับ/ไม่ปลอก)
        // -------------------------------------------------------
        $days = []; // index ตาม offset ที่มีจริง (0=อาทิตย์..4=พฤหัส) -> ['dayId','date','peeled']
        for ($offset = 0; $offset <= 4; $offset++) {
            $date = addDays($sunday, $offset);
            if ($date > $rangeEnd) {
                break;
            }
            $dateStr = $date->format('Y-m-d');

            // รอบรับมะพร้าว: เดินต่อเนื่องข้ามสัปดาห์ ไม่รีเซ็ตตอนสัปดาห์หยุดทำงาน
            $entry = $rotationEntries[$rotationEntryIndex];
            $gardenId = $entry['garden_id'];
            $rotationDayInEntry++;
            if ($rotationDayInEntry >= $entry['days']) {
                $rotationDayInEntry = 0;
                $rotationEntryIndex = ($rotationEntryIndex + 1) % count($rotationEntries);
            }

            $treeCount = mt_rand(TREES_PER_DAY_MIN, TREES_PER_DAY_MAX);
            $yieldPerTree = seasonYieldPerTree($date) * dailyNoise();
            $coconutCount = (int) round($treeCount * $yieldPerTree);

            $insertDay->execute([$dateStr]);
            $dayId = (int) $pdo->lastInsertId();
            $counts['production_days']++;

            $insertDelivery->execute([
                $gardenId, $dateStr, $treeCount, TREE_LABOR_RATE_PER_TREE,
                $coconutCount, COCONUT_PURCHASE_RATE_PER_UNIT, COCONUT_CARRY_RATE_PER_UNIT,
            ]);
            $counts['garden_deliveries']++;

            $insertPeeling->execute([$dayId, $coconutCount, PEELING_WAGE_RATE_PER_COCONUT]);
            $counts['peeling_logs']++;

            // ค่าใช้จ่าย: น้ำมันทุกวันที่ไปรับ (1 วัน = 1 ครั้งที่ไปรับ 1 สวนตามสเปก)
            $fuelAmount = (float) mt_rand(FUEL_COST_MIN, FUEL_COST_MAX);
            $insertExpense->execute([$dateStr, 'fuel', $fuelAmount]);
            $counts['expenses']++;
            $addMonthlyExpense(monthKey($date), $fuelAmount);

            // ต้นทุนขาเข้าของวันนี้ (รวมในรายจ่ายรายเดือน แม้ไม่ได้อยู่ใน expenses table
            // ตาม schema — นี่คือต้นทุนจริงของธุรกิจ จึงต้องรวมในกำไร/ขาดทุนรายเดือน)
            $deliveryCost = $treeCount * TREE_LABOR_RATE_PER_TREE
                + $coconutCount * (COCONUT_PURCHASE_RATE_PER_UNIT + COCONUT_CARRY_RATE_PER_UNIT);
            $addMonthlyExpense(monthKey($date), $deliveryCost);
            // ค่าแรงปลอกของวันนี้ เช่นเดียวกัน
            $peelingWageCost = $coconutCount * PEELING_WAGE_RATE_PER_COCONUT;
            $addMonthlyExpense(monthKey($date), $peelingWageCost);

            $days[$offset] = ['dayId' => $dayId, 'date' => $date, 'peeled' => $coconutCount];

            $totalReceived += $coconutCount;
            $totalPeeled += $coconutCount;
            $huskAccumCoconuts += $coconutCount;

            // ขายเปลือก: ทุกครั้งที่ปลอกสะสมครบ 12,500 ลูก ขาย 2 คัน หักยอดออกจากสะสม
            while ($huskAccumCoconuts >= HUSK_SALE_THRESHOLD_COCONUTS) {
                $huskAccumCoconuts -= HUSK_SALE_THRESHOLD_COCONUTS;
                $insertHusk->execute([$dateStr, HUSK_TRUCKS_PER_SALE, HUSK_PRICE_PER_TRUCK]);
                $counts['husk_sales']++;
                $huskRevenue = HUSK_TRUCKS_PER_SALE * HUSK_PRICE_PER_TRUCK;
                $addMonthlyRevenue(monthKey($date), $huskRevenue);
            }
        }

        if (empty($days)) {
            continue; // ขอบเขตวันที่ตัดพอดี ไม่มีวันทำงานเหลือในสัปดาห์นี้แล้ว
        }

        // -------------------------------------------------------
        // 2) คัด: ขายทั้งลูก vs แปรรูป เป้า = ค่าที่น้อยกว่าระหว่าง 1,200 ลูก
        //    กับ 40% ของมะพร้าวที่รับทั้งสัปดาห์ กระจายไม่เท่ากันตามวัน
        //    จำกัดไม่เกินที่ปลอกได้ของวันนั้น
        // -------------------------------------------------------
        $offsets = array_keys($days);
        $weekTotalPeeled = array_sum(array_column($days, 'peeled'));
        $wholeSaleTarget = min(
            WHOLE_SALE_TARGET_PER_WORKING_WEEK,
            (int) round($weekTotalPeeled * WHOLE_SALE_FRACTION_CAP)
        );
        $wholeSaleTarget = min($wholeSaleTarget, $weekTotalPeeled);

        $caps = array_column($days, 'peeled');
        $sellWholeAlloc = distributeUnevenly($wholeSaleTarget, $caps);

        foreach ($offsets as $i => $offset) {
            $sellWhole = $sellWholeAlloc[$i];
            $process = $days[$offset]['peeled'] - $sellWhole;
            $days[$offset]['sellWhole'] = $sellWhole;
            $days[$offset]['process'] = $process;

            $dayId = $days[$offset]['dayId'];
            $date = $days[$offset]['date'];
            $dateStr = $date->format('Y-m-d');

            $insertSorting->execute([$dayId, $sellWhole, $process]);
            $counts['sorting_logs']++;

            if ($sellWhole > 0) {
                $insertWholeSale->execute([$dayId, $sellWhole, WHOLE_COCONUT_PRICE]);
                $counts['whole_coconut_sales']++;
                $totalSoldWhole += $sellWhole;
                $addMonthlyRevenue(monthKey($date), $sellWhole * WHOLE_COCONUT_PRICE);
            }
        }

        // -------------------------------------------------------
        // 3) เฉาะ: อาทิตย์-พฤหัส (offset 0-4) ตาม process_count ของวันเดียวกันทันที
        //    (ศุกร์ไม่รับ/ไม่ปลอก จึงไม่มี process_count ให้เฉาะ — ไม่มีการยกยอดข้ามสัปดาห์แล้ว)
        //    วันอาทิตย์อัตราของเสียยังสูงกว่าวันอื่นเหมือนเดิม
        // -------------------------------------------------------
        $weekCrackedTotal = 0;
        $goodByOffset = [];   // offset => ลูกดีจากการเฉาะ (ใช้ทำ staining วันถัดไป)
        $wasteByOffset = [];  // offset => ลูกเสียจากการเฉาะ (ใช้ทำเนื้อแห้งวันถัดไป)

        foreach ($offsets as $offset) {
            $isSunday = $offset === 0;
            $crackAmount = $days[$offset]['process'];

            $dayId = $days[$offset]['dayId'];
            $date = $days[$offset]['date'];
            $dateStr = $date->format('Y-m-d');

            if ($crackAmount <= 0) {
                $insertCracking->execute([$dayId, 0, 'none']);
                $counts['cracking_logs']++;
                $goodByOffset[$offset] = 0;
                $wasteByOffset[$offset] = 0;
                continue;
            }

            $wasteRate = $isSunday
                ? randFloat(CRACK_WASTE_RATE_SUNDAY_MIN, CRACK_WASTE_RATE_SUNDAY_MAX, 2)
                : randFloat(CRACK_WASTE_RATE_WEEKDAY_MIN, CRACK_WASTE_RATE_WEEKDAY_MAX, 2);
            $wastedCount = (int) round($crackAmount * $wasteRate / 100);
            $goodCount = $crackAmount - $wastedCount;
            $wasteLevel = wasteLevelFromRate($wasteRate);

            $insertCracking->execute([$dayId, $crackAmount, $wasteLevel]);
            $counts['cracking_logs']++;

            $totalCracked += $crackAmount;
            $weekCrackedTotal += $crackAmount;
            $goodByOffset[$offset] = $goodCount;
            $wasteByOffset[$offset] = $wastedCount;

            // กะลา: สะสมจากทุกลูกที่เฉาะ ขายเมื่อสะสมถึง 550-600 กก. (หักยอดที่ขายออกจากสะสม)
            $shellAccumKg += $crackAmount * SHELL_KG_PER_CRACKED_COCONUT;
            while ($shellAccumKg >= SHELL_SALE_WEIGHT_MIN) {
                $saleWeight = $shellAccumKg >= SHELL_SALE_WEIGHT_MAX
                    ? round(randFloat(SHELL_SALE_WEIGHT_MIN, SHELL_SALE_WEIGHT_MAX, 2), 2)
                    : round($shellAccumKg, 2);
                $shellAccumKg -= $saleWeight;
                $shellPrice = randFloat(SHELL_PRICE_MIN, SHELL_PRICE_MAX, 2);
                $insertShell->execute([$dateStr, $saleWeight, $shellPrice]);
                $counts['shell_sales']++;
                $addMonthlyRevenue(monthKey($date), $saleWeight * $shellPrice);
            }
        }

        // -------------------------------------------------------
        // 3.5) วันศุกร์ (offset 5) ไม่รับ/ไม่ปลอก/ไม่คัด/ไม่เฉาะ — มีไว้ให้ "สี" เท่านั้น
        //    ต้องสร้างแถว production_days ไว้ให้ staining_logs อ้างอิง (สีผลเฉาะวันพฤหัส)
        // -------------------------------------------------------
        $fridayDate = addDays($sunday, 5);
        if (isset($days[4]) && $fridayDate <= $rangeEnd) {
            $insertDay->execute([$fridayDate->format('Y-m-d')]);
            $fridayDayId = (int) $pdo->lastInsertId();
            $counts['production_days']++;
            $days[5] = ['dayId' => $fridayDayId, 'date' => $fridayDate];
        }

        // -------------------------------------------------------
        // 4) สี: วันถัดจากวันเฉาะ (จันทร์-ศุกร์) อ้าง source_day_id จากวันเฉาะ
        //    meat_kg จากลูกดี (26.6 / ขนาดลูกรายสัปดาห์), skin_kg_estimate = 3.7% ของเนื้อขาว,
        //    dried_meat_waste_kg จากลูกเสีย (เนื้อแห้ง = ลูกเสีย x 0.025 กก.)
        // -------------------------------------------------------
        $weekMeatTotal = 0.0;
        foreach ($goodByOffset as $offset => $goodCount) {
            $stainOffset = $offset + 1;
            if (!isset($days[$stainOffset])) {
                continue; // ขอบเขตวันที่ตัดพอดี (ไม่มีวันถัดไปในสัปดาห์นี้/ช่วงข้อมูล) — ข้าม
            }
            $stainDayId = $days[$stainOffset]['dayId'];
            $sourceDayId = $days[$offset]['dayId'];
            $wastedCount = $wasteByOffset[$offset];

            $meatKg = round($goodCount * $meatKgPerGoodCoconut, 2);
            $skinKg = round($meatKg * SKIN_RATIO_OF_MEAT, 2);
            $driedMeatWasteKg = round($wastedCount * DRIED_MEAT_KG_PER_WASTED_COCONUT, 2);

            $insertStaining->execute([$stainDayId, $sourceDayId, $meatKg, $skinKg, $driedMeatWasteKg]);
            $counts['staining_logs']++;

            $weekMeatTotal += $meatKg;
            $driedMeatAccumKg += $driedMeatWasteKg;
            $skinAccumKg += $skinKg;
        }

        // -------------------------------------------------------
        // 5) น้ำ+เนื้อขาวรายสัปดาห์: water_bags รวมจากผลผลิตจริงของสัปดาห์นี้
        //    (ใช้ขนาดลูกรายสัปดาห์เดียวกับที่คุม meat_kg ด้านบน — เดินสายเดียวกัน)
        // -------------------------------------------------------
        $weekWaterBags = $coconutSizeRatio > 0 ? (int) round($weekCrackedTotal / $coconutSizeRatio) : 0;

        $waterPrice = nextWeeklyPrice($prevWaterPrice, $fraction, WATER_PRICE_PEAK_MIN, WATER_PRICE_PEAK_MAX);
        $meatPrice = nextWeeklyPrice($prevMeatPrice, $fraction, MEAT_PRICE_PEAK_MIN, MEAT_PRICE_PEAK_MAX);
        $prevWaterPrice = $waterPrice;
        $prevMeatPrice = $meatPrice;

        $sundayStr = $sunday->format('Y-m-d');
        $weekLastDate = isset($days[5]) ? $days[5]['date'] : $days[max($offsets)]['date'];
        $saturdayStr = addDays($sunday, 6)->format('Y-m-d');

        $insertQuote->execute([$sundayStr, $waterPrice, $meatPrice]);
        $counts['weekly_price_quotes']++;

        $waterRevenue = round($weekWaterBags * $waterPrice * randFloat(0.97, 1.03, 3), 2);
        $meatRevenue = round($weekMeatTotal * $meatPrice * randFloat(0.97, 1.03, 3), 2);

        // สัปดาห์ทั้งหมด insert เป็น confirmed ก่อน แล้วค่อย UPDATE 2 สัปดาห์สุดท้ายเป็น pending
        // ทีหลัง (ตอนรู้แน่ชัดแล้วว่าสัปดาห์ไหนคือ 2 สัปดาห์ทำงานสุดท้ายจริงๆ)
        $insertSettlement->execute([
            $sundayStr, $saturdayStr, $weekWaterBags, $waterRevenue,
            round($weekMeatTotal, 2), $meatRevenue, 'confirmed',
        ]);
        $counts['weekly_settlements']++;
        $weekSettlementKeys[] = $sundayStr;

        $addMonthlyRevenue(monthKey($weekLastDate), $waterRevenue + $meatRevenue);

        // น้ำแข็ง: ทุกสัปดาห์ที่ทำงาน ค่าคงที่ 260 บาท บันทึกวันอาทิตย์ (วันแรกของสัปดาห์)
        $insertExpense->execute([$sundayStr, 'ice', ICE_COST_PER_WORKING_WEEK]);
        $counts['expenses']++;
        $addMonthlyExpense(monthKey($sunday), ICE_COST_PER_WORKING_WEEK);

        // ถุงน้ำ: สะสมจากถุงที่ใช้จริงของสัปดาห์นี้ (chain กับ water_bags ด้านบน)
        // ซื้อแพ็คใหม่ทุกครั้งที่สะสมครบ 135 ใบ
        $waterBagAccum += $weekWaterBags;
        while ($waterBagAccum >= WATER_BAG_PACK_SIZE) {
            $waterBagAccum -= WATER_BAG_PACK_SIZE;
            $insertExpense->execute([$sundayStr, 'bag', WATER_BAG_PACK_PRICE]);
            $counts['expenses']++;
            $addMonthlyExpense(monthKey($sunday), WATER_BAG_PACK_PRICE);
        }

        // เนื้อแห้ง+ผิว: ขายทุก 2 สัปดาห์ที่ทำงาน น้ำหนัก = สะสมตั้งแต่ขายครั้งก่อน
        // เนื้อแห้ง: ถ้ายอดสะสมตอนขายน้อยกว่า 2 กก. ครั้งนั้นไม่มีเนื้อแห้ง (NULL) ยกยอดไปครั้งถัดไป
        // ผิว: ขายทุกครั้งโดยไม่มีเกณฑ์ขั้นต่ำ
        $workingWeekCount++;
        if ($workingWeekCount % DRIED_MEAT_SKIN_SALE_INTERVAL_WEEKS === 0) {
            $skinPrice = randFloat(SKIN_PRICE_MIN, SKIN_PRICE_MAX, 2);
            $skinKgTotal = round($skinAccumKg, 2);
            $skinAccumKg = 0.0;

            if ($driedMeatAccumKg >= DRIED_MEAT_MIN_SALE_KG) {
                $driedMeatKg = round($driedMeatAccumKg, 2);
                $driedMeatPrice = randFloat(DRIED_MEAT_PRICE_MIN, DRIED_MEAT_PRICE_MAX, 2);
                $driedMeatAccumKg = 0.0;
            } else {
                $driedMeatKg = null;
                $driedMeatPrice = null;
                // ยอดไม่ถึง 2 กก. — ไม่ขายรอบนี้ ไม่รีเซ็ตสะสม ยกไปรวมกับรอบขายถัดไป
            }

            $insertDriedMeatSkin->execute([
                $weekLastDate->format('Y-m-d'), $driedMeatKg, $driedMeatPrice, $skinKgTotal, $skinPrice,
            ]);
            $counts['dried_meat_skin_sales']++;
            $addMonthlyRevenue(
                monthKey($weekLastDate),
                ($driedMeatKg !== null ? $driedMeatKg * $driedMeatPrice : 0.0) + $skinKgTotal * $skinPrice
            );
        }

        // เก็บสถิติสัปดาห์สำหรับสรุปผลท้ายสคริปต์ (แยกช่วงดก/ขาดคอ ตามนิยามเดือน พ.ค.-ต.ค.)
        $weekProfit = $currentWeekRevenue - $currentWeekExpense;
        if (isPeakMonthForSummary($sunday)) {
            $peakWeekReceived[] = $weekTotalPeeled;
            $peakWeekWaterBags[] = $weekWaterBags;
            $peakWeekMeatKg[] = $weekMeatTotal;
            $peakWeekProfit[] = $weekProfit;
        } else {
            $lowWeekProfit[] = $weekProfit;
        }
    }

    // 2 สัปดาห์ทำงานสุดท้าย (ตามวันที่จริง) ให้เป็น pending ที่เหลือ confirmed ตามที่ insert ไว้แล้ว
    $pendingWeekKeys = array_slice($weekSettlementKeys, -2);
    if (!empty($pendingWeekKeys)) {
        $placeholders = implode(',', array_fill(0, count($pendingWeekKeys), '?'));
        $updatePending = $pdo->prepare(
            "UPDATE weekly_settlements SET payment_status = 'pending' WHERE week_start_date IN ($placeholders)"
        );
        $updatePending->execute($pendingWeekKeys);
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
echo '=== ช่วงข้อมูล ' . RANGE_START . ' ถึง ' . RANGE_END . ' ===' . PHP_EOL . PHP_EOL;

if ($resetRequested) {
    echo '=== ล้างข้อมูลเดิม (--reset) ===' . PHP_EOL;
    foreach ($deletedCounts as $table => $n) {
        echo $table . ': ลบ ' . $n . ' แถว' . PHP_EOL;
    }
    echo PHP_EOL;
}

echo '=== จำนวนแถวที่สร้างใหม่ ===' . PHP_EOL;
foreach ($counts as $table => $count) {
    echo $table . ': ' . $count . ' แถว' . PHP_EOL;
}
echo PHP_EOL;

echo '=== ยอดรวมลูกมะพร้าว (ต้องสอดคล้องกันทั้งสาย) ===' . PHP_EOL;
echo 'รับ:          ' . $totalReceived . ' ลูก' . PHP_EOL;
echo 'ปลอก:         ' . $totalPeeled . ' ลูก' . PHP_EOL;
echo 'ขายทั้งลูก:    ' . $totalSoldWhole . ' ลูก' . PHP_EOL;
echo 'เฉาะ:         ' . $totalCracked . ' ลูก' . PHP_EOL;
$receivedEqualsPeeled = $totalReceived === $totalPeeled;
$peeledEqualsSum = $totalPeeled === ($totalSoldWhole + $totalCracked);
echo 'ตรวจสอบ รับ=ปลอก: ' . ($receivedEqualsPeeled ? 'ผ่าน' : 'ไม่ผ่าน!') . PHP_EOL;
echo 'ตรวจสอบ ปลอก=ขายทั้งลูก+เฉาะ: ' . ($peeledEqualsSum ? 'ผ่าน' : 'ไม่ผ่าน!') . PHP_EOL;
echo PHP_EOL;

echo '=== ค่าเฉลี่ยต่อสัปดาห์ที่ทำงานช่วงดก (พ.ค.-ต.ค.) ===' . PHP_EOL;
$peakWeeks = count($peakWeekReceived);
if ($peakWeeks > 0) {
    echo 'จำนวนสัปดาห์ที่ทำงานช่วงดก: ' . $peakWeeks . ' สัปดาห์' . PHP_EOL;
    echo 'ลูกที่รับเฉลี่ย/สัปดาห์:   ' . round(array_sum($peakWeekReceived) / $peakWeeks, 1)
        . ' ลูก (เทียบ ~3,150)' . PHP_EOL;
    echo 'ถุงน้ำเฉลี่ย/สัปดาห์:      ' . round(array_sum($peakWeekWaterBags) / $peakWeeks, 1)
        . ' ถุง (เทียบ ~30)' . PHP_EOL;
    echo 'เนื้อขาวเฉลี่ย/สัปดาห์:    ' . round(array_sum($peakWeekMeatKg) / $peakWeeks, 1)
        . ' กก. (เทียบ ~750)' . PHP_EOL;
} else {
    echo '(ไม่มีสัปดาห์ทำงานช่วงดกในช่วงข้อมูลนี้)' . PHP_EOL;
}
echo PHP_EOL;

echo '=== ค่าเฉลี่ยกำไรต่อสัปดาห์ที่ทำงาน (แยกช่วงดก/ขาดคอ) ===' . PHP_EOL;
if (!empty($peakWeekProfit)) {
    echo 'ช่วงดก:    ' . number_format(array_sum($peakWeekProfit) / count($peakWeekProfit), 2)
        . ' บาท/สัปดาห์ (' . count($peakWeekProfit) . ' สัปดาห์)' . PHP_EOL;
} else {
    echo 'ช่วงดก:    (ไม่มีสัปดาห์ทำงานช่วงดก)' . PHP_EOL;
}
if (!empty($lowWeekProfit)) {
    echo 'ช่วงขาดคอ:  ' . number_format(array_sum($lowWeekProfit) / count($lowWeekProfit), 2)
        . ' บาท/สัปดาห์ (' . count($lowWeekProfit) . ' สัปดาห์)' . PHP_EOL;
} else {
    echo 'ช่วงขาดคอ:  (ไม่มีสัปดาห์ทำงานช่วงขาดคอ)' . PHP_EOL;
}
echo PHP_EOL;

echo '=== ตารางรายเดือน: รายรับ / รายจ่าย / กำไร (บาท) ===' . PHP_EOL;
echo '(รายรับ = ขายทั้งลูก+เปลือก+กะลา+เนื้อแห้ง/ผิว+น้ำ/เนื้อขาวรายสัปดาห์ | '
    . 'รายจ่าย = ต้นทุนรับซื้อ+ค่าแรงขึ้น/ปลอก+น้ำมัน+น้ำแข็ง+ถุงน้ำ)' . PHP_EOL;
ksort($monthly);
$grandRevenue = 0.0;
$grandExpense = 0.0;
printf('%-10s %18s %18s %18s' . PHP_EOL, 'เดือน', 'รายรับ', 'รายจ่าย', 'กำไร');
foreach ($monthly as $ym => $data) {
    $profit = $data['revenue'] - $data['expense'];
    $grandRevenue += $data['revenue'];
    $grandExpense += $data['expense'];
    printf('%-10s %18s %18s %18s' . PHP_EOL, $ym,
        number_format($data['revenue'], 2), number_format($data['expense'], 2), number_format($profit, 2));
}
printf('%-10s %18s %18s %18s' . PHP_EOL, 'รวม',
    number_format($grandRevenue, 2), number_format($grandExpense, 2), number_format($grandRevenue - $grandExpense, 2));
echo PHP_EOL;

if (!empty($unmatchedRotationNames)) {
    echo '=== ชื่อในรอบรับมะพร้าวที่จับคู่กับ gardens/garden_aliases ไม่ได้ ('
        . count($unmatchedRotationNames) . ' ชื่อ) — ไม่ได้ใช้ในรอบ ===' . PHP_EOL;
    foreach ($unmatchedRotationNames as $name) {
        echo '  - ' . $name . PHP_EOL;
    }
    echo PHP_EOL;
}

if (!empty($gardensNotInRotation)) {
    echo '=== สวนที่มีจริงในฐานข้อมูลแต่ไม่อยู่ในรอบที่ให้มา ('
        . count($gardensNotInRotation) . ' สวน) — ไม่ได้รับมะพร้าวในช่วงข้อมูลนี้ ===' . PHP_EOL;
    foreach ($gardensNotInRotation as $name) {
        echo '  - ' . $name . PHP_EOL;
    }
    echo PHP_EOL;
}

echo ($committed ? 'commit สำเร็จ' : 'commit ไม่สำเร็จ') . PHP_EOL;
