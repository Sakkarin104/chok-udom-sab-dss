<?php
/**
 * includes/header.php
 * ส่วนหัวมาตรฐานของทุกหน้า — include ไฟล์นี้ที่ต้นไฟล์แต่ละหน้า
 * ตัวแปร $pageTitle (ถ้าตั้งไว้ก่อน include) จะใช้เป็นชื่อหน้านั้นๆ
 */
if (!isset($pageTitle)) {
    $pageTitle = 'ล๊งโชคอุดมทรัพย์';
}

$currentPage = basename($_SERVER['SCRIPT_NAME']);

function navLinkClass(string $page, string $currentPage): string
{
    return 'site-nav__link' . ($page === $currentPage ? ' is-active' : '');
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> | ระบบ DSS ล๊งโชคอุดมทรัพย์</title>
    <link rel="stylesheet" href="assets/css/style.css?v=20261019-2">
    <link rel="icon" href="assets/img/logo.png">
</head>
<body>
    <div class="app-shell">
        <nav class="site-nav" id="site-navigation">
            <div class="site-nav__brand">
                <img src="assets/img/logo.png" alt="โลโก้ล๊งโชคอุดมทรัพย์" class="site-nav__logo">
                ล๊งโชคอุดมทรัพย์
            </div>

            <a href="index.php" class="<?= navLinkClass('index.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 11 9-7 9 7v9H3z"></path><path d="M9 20v-6h6v6"></path></svg>หน้าแรก</a>

            <div class="site-nav__group">
                <p class="site-nav__group-title">บันทึกงาน</p>
                <a href="daily-log.php" class="<?= navLinkClass('daily-log.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l3 3v15H6z"></path><path d="m9 16 6-6M13 9l2 2"></path></svg>บันทึกประจำวัน (ปลอก/คัด)</a>
                <a href="processing-log.php" class="<?= navLinkClass('processing-log.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="m14 4 6 6M13 5l6 6-9 9-5 1 1-5z"></path><path d="m5 19 4-4"></path></svg>บันทึกการผลิต (เฉาะ/สี)</a>
                <a href="garden-deliveries.php" class="<?= navLinkClass('garden-deliveries.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20V5M12 9C8 9 6 7 5 4c4 0 6 2 7 5M12 12c4 0 6-2 7-5-4 0-6 2-7 5"></path><path d="M7 20h10"></path></svg>รับมะพร้าวจากสวน</a>
            </div>

            <div class="site-nav__group">
                <p class="site-nav__group-title">ขายและค่าใช้จ่าย</p>
                <a href="sales.php" class="<?= navLinkClass('sales.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"></circle><path d="M15 9.5c-.7-.7-1.6-1-2.8-1-1.3 0-2.2.6-2.2 1.5s.8 1.3 2.4 1.6 2.6.8 2.6 1.8-1 1.7-2.5 1.7c-1.2 0-2.2-.4-2.9-1.1M12 6v2.5M12 15.5V18"></path></svg>การขาย</a>
                <a href="weekly-settlement.php" class="<?= navLinkClass('weekly-settlement.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3s6 6.5 6 11a6 6 0 1 1-12 0c0-4.5 6-11 6-11z"></path></svg>ราคา/ยอดขายรายสัปดาห์</a>
                <a href="expenses.php" class="<?= navLinkClass('expenses.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18H6z"></path><path d="M9 7h6M9 11h6M9 15h4"></path></svg>ค่าใช้จ่าย</a>
            </div>

            <div class="site-nav__group">
                <p class="site-nav__group-title">สวน</p>
                <a href="gardens.php" class="<?= navLinkClass('gardens.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 11 9-7 9 7v9H3z"></path><path d="M7 20v-5h10v5M9 11h.01M15 11h.01"></path></svg>จัดการสวน</a>
                <a href="supplier-scorecard.php" class="<?= navLinkClass('supplier-scorecard.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="m12 4 2.5 5 5.5.8-4 3.9.9 5.5-4.9-2.6-4.9 2.6.9-5.5-4-3.9 5.5-.8z"></path></svg>เทียบคุณภาพสวน</a>
            </div>

            <div class="site-nav__group">
                <p class="site-nav__group-title">วิเคราะห์</p>
                <a href="dashboard.php" class="<?= navLinkClass('dashboard.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 19V9M12 19V5M19 19v-7"></path><path d="M3 19h18"></path></svg>ภาพรวมย้อนหลัง</a>
                <a href="forecast.php" class="<?= navLinkClass('forecast.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 16l5-5 4 4 7-8"></path><path d="M16 7h4v4"></path></svg>พยากรณ์ล่วงหน้า</a>
                <a href="production-simulator.php" class="<?= navLinkClass('production-simulator.php', $currentPage) ?>"><svg class="icon icon-nav" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"></path><circle cx="8" cy="6" r="2"></circle><circle cx="16" cy="12" r="2"></circle><circle cx="10" cy="18" r="2"></circle></svg>วางแผนจากเป้าหมาย</a>
            </div>
        </nav>
        <div class="site-nav__backdrop" id="site-nav-backdrop"></div>

        <div class="app-shell__content">
            <header class="site-header">
                <div class="site-header__brand">
                    <img src="assets/img/logo.png" alt="โลโก้ล๊งโชคอุดมทรัพย์" class="site-header__logo">
                    ล๊งโชคอุดมทรัพย์
                </div>
                <button type="button" class="site-header__menu-toggle" aria-controls="site-navigation"
                        aria-expanded="false" aria-label="เปิดเมนู">
                    <svg class="icon icon-menu" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M4 7h16M4 12h16M4 17h16"></path>
                    </svg>
                </button>
            </header>
            <script>
                (function () {
                    var toggle = document.querySelector('.site-header__menu-toggle');
                    var navigation = document.getElementById('site-navigation');
                    var backdrop = document.getElementById('site-nav-backdrop');

                    if (!toggle || !navigation) {
                        return;
                    }

                    function closeNav() {
                        navigation.classList.remove('is-open');
                        if (backdrop) { backdrop.classList.remove('is-open'); }
                        toggle.setAttribute('aria-expanded', 'false');
                        toggle.setAttribute('aria-label', 'เปิดเมนู');
                    }

                    function openNav() {
                        navigation.classList.add('is-open');
                        if (backdrop) { backdrop.classList.add('is-open'); }
                        toggle.setAttribute('aria-expanded', 'true');
                        toggle.setAttribute('aria-label', 'ปิดเมนู');
                    }

                    toggle.addEventListener('click', function () {
                        if (navigation.classList.contains('is-open')) {
                            closeNav();
                        } else {
                            openNav();
                        }
                    });

                    if (backdrop) {
                        backdrop.addEventListener('click', closeNav);
                    }

                    navigation.addEventListener('click', function (event) {
                        if (event.target.closest('a')) {
                            closeNav();
                        }
                    });

                    document.addEventListener('keydown', function (event) {
                        if (event.key === 'Escape') {
                            closeNav();
                        }
                    });
                }());
            </script>
            <main class="site-main">
