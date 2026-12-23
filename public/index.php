<?php
/**
 * public/index.php
 * ----------------------------------------------------------
 * หน้าแรกของระบบ — ทางลัดไปยังงานประจำวัน ข้อมูลพื้นฐาน
 * และหน้าวิเคราะห์ พร้อมแสดงสถานะการเชื่อมต่อฐานข้อมูลแบบย่อ
 * ----------------------------------------------------------
 */
require_once __DIR__ . '/../config/database.php';

$pageTitle = 'หน้าแรก';
$dbStatus = null;
$dbError = null;
$tableCounts = [];

try {
    $pdo = getDbConnection();
    $dbStatus = true;

    // ดึงรายชื่อตารางทั้งหมด + จำนวนแถวในแต่ละตาราง เป็น sanity
    // check ง่ายๆ ว่าโครงสร้างที่สร้างไว้ครบและเข้าถึงได้จริง
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        // ชื่อตารางมาจาก SHOW TABLES ของฐานข้อมูลเราเอง ไม่ใช่ input
        // จากผู้ใช้ จึงปลอดภัยที่จะต่อ string ตรงนี้ (ไม่มีช่องให้ SQL
        // Injection เพราะไม่ได้รับค่าจากฟอร์ม/URL)
        $count = $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        $tableCounts[$table] = $count;
    }
} catch (PDOException $e) {
    $dbStatus = false;
    $dbError = $e->getMessage();
}

$shortcutGroups = [
    [
        'title' => 'งานประจำวัน',
        'class' => 'shortcut-group--daily',
        'items' => [
            ['title' => 'บันทึกประจำวัน (ปลอก/คัด)', 'description' => 'บันทึกจำนวนปลอกและคัดมะพร้าวในแต่ละวัน', 'url' => 'daily-log.php'],
            ['title' => 'บันทึกการผลิต (เฉาะ/สี)', 'description' => 'ติดตามขั้นตอนเฉาะและสีของมะพร้าว', 'url' => 'processing-log.php'],
            ['title' => 'การขาย', 'description' => 'บันทึกรายการขายสินค้าแต่ละประเภท', 'url' => 'sales.php'],
            ['title' => 'รับมะพร้าวจากสวน', 'description' => 'บันทึกการรับของและต้นทุนจากแต่ละสวน', 'url' => 'garden-deliveries.php'],
            ['title' => 'ค่าใช้จ่าย', 'description' => 'บันทึกค่าใช้จ่ายเบ็ดเตล็ดของล๊ง', 'url' => 'expenses.php'],
        ],
    ],
    [
        'title' => 'ข้อมูลพื้นฐาน',
        'class' => 'shortcut-group--basic',
        'items' => [
            ['title' => 'จัดการสวน', 'description' => 'ดูแลข้อมูลสวนและชื่อเรียกอื่น', 'url' => 'gardens.php'],
            ['title' => 'ราคา/ยอดขายรายสัปดาห์ (น้ำ+เนื้อขาว)', 'description' => 'บันทึกราคาและยอดสรุปของน้ำกับเนื้อขาว', 'url' => 'weekly-settlement.php'],
        ],
    ],
    [
        'title' => 'วิเคราะห์และภาพรวม',
        'class' => 'shortcut-group--analysis',
        'items' => [
            ['title' => 'ภาพรวม/เป้าหมาย', 'description' => 'ดูรายรับ รายจ่าย กำไร และเป้าหมายรายเดือน', 'url' => 'dashboard.php'],
            ['title' => 'เทียบคุณภาพสวน', 'description' => 'เปรียบเทียบต้นทุนและคุณภาพของแต่ละสวน', 'url' => 'supplier-scorecard.php'],
        ],
    ],
];

require_once __DIR__ . '/../includes/header.php';
?>

<section class="home-hero">
    <svg class="home-hero__pattern" viewBox="0 0 600 220" preserveAspectRatio="none" aria-hidden="true">
        <path d="M-30 185C120 35 245 45 365 170S570 210 640 55"></path>
        <path d="M40 220C170 80 275 80 390 185S555 215 625 105"></path>
    </svg>
    <p class="home-hero__eyebrow">ระบบจัดการล๊งมะพร้าว</p>
    <h1>ล๊งโชคอุดมทรัพย์</h1>
    <p class="home-hero__tagline">จัดการงานประจำวัน ดูต้นทุน และตัดสินใจจากข้อมูลได้ในที่เดียว</p>
</section>

<div class="home-heading">
    <div>
        <p class="eyebrow">ระบบ DSS ล๊งโชคอุดมทรัพย์</p>
        <h1 class="section-title">เลือกงานที่ต้องการทำ</h1>
        <p class="form-hint">ทางลัดสำหรับบันทึกข้อมูลและดูภาพรวมของล๊ง</p>
    </div>
    <?php if ($dbStatus): ?>
        <div class="system-status-badge" role="status">
            <span class="system-status-badge__dot" aria-hidden="true"></span>
            ระบบพร้อมใช้งาน
        </div>
    <?php else: ?>
        <div class="system-status-badge system-status-badge--error" role="alert">
            <span class="system-status-badge__dot" aria-hidden="true"></span>
            เชื่อมต่อฐานข้อมูลไม่สำเร็จ
        </div>
    <?php endif; ?>
</div>

<?php if (!$dbStatus): ?>
    <div class="card alert-card">
        <p class="status-error">✗ เชื่อมต่อฐานข้อมูลไม่สำเร็จ</p>
        <p><?= htmlspecialchars($dbError) ?></p>
    </div>
<?php endif; ?>

<?php foreach ($shortcutGroups as $group): ?>
    <section class="shortcut-group <?= htmlspecialchars($group['class']) ?>">
        <h2 class="shortcut-group__title"><?= htmlspecialchars($group['title']) ?></h2>
        <div class="shortcut-grid">
            <?php foreach ($group['items'] as $item): ?>
                <a class="shortcut-card shortcut-card--<?= htmlspecialchars($group['class']) ?>" href="<?= htmlspecialchars($item['url']) ?>">
                    <?php if ($item['url'] === 'daily-log.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l3 3v15H6z"></path><path d="m9 16 6-6M13 9l2 2"></path></svg>
                    <?php elseif ($item['url'] === 'processing-log.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m14 4 6 6M13 5l6 6-9 9-5 1 1-5z"></path><path d="m5 19 4-4"></path></svg>
                    <?php elseif ($item['url'] === 'sales.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"></circle><path d="M15 9.5c-.7-.7-1.6-1-2.8-1-1.3 0-2.2.6-2.2 1.5s.8 1.3 2.4 1.6 2.6.8 2.6 1.8-1 1.7-2.5 1.7c-1.2 0-2.2-.4-2.9-1.1M12 6v2.5M12 15.5V18"></path></svg>
                    <?php elseif ($item['url'] === 'garden-deliveries.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20V5M12 9C8 9 6 7 5 4c4 0 6 2 7 5M12 12c4 0 6-2 7-5-4 0-6 2-7 5"></path><path d="M7 20h10"></path></svg>
                    <?php elseif ($item['url'] === 'expenses.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18H6z"></path><path d="M9 7h6M9 11h6M9 15h4"></path></svg>
                    <?php elseif ($item['url'] === 'gardens.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 11 9-7 9 7v9H3z"></path><path d="M7 20v-5h10v5M9 11h.01M15 11h.01"></path></svg>
                    <?php elseif ($item['url'] === 'weekly-settlement.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3s6 6.5 6 11a6 6 0 1 1-12 0c0-4.5 6-11 6-11z"></path></svg>
                    <?php elseif ($item['url'] === 'dashboard.php'): ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 19V9M12 19V5M19 19v-7"></path><path d="M3 19h18"></path></svg>
                    <?php else: ?>
                        <svg class="shortcut-card__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m12 4 2.5 5 5.5.8-4 3.9.9 5.5-4.9-2.6-4.9 2.6.9-5.5-4-3.9 5.5-.8z"></path></svg>
                    <?php endif; ?>
                    <span class="shortcut-card__arrow" aria-hidden="true">→</span>
                    <span class="shortcut-card__title"><?= htmlspecialchars($item['title']) ?></span>
                    <span class="shortcut-card__description"><?= htmlspecialchars($item['description']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
