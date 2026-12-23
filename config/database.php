<?php
/**
 * config/database.php
 * ----------------------------------------------------------
 * จุดเชื่อมต่อฐานข้อมูลกลาง — ทุกไฟล์ในระบบเรียกใช้ไฟล์นี้แทนการ
 * เปิดการเชื่อมต่อเอง เพื่อให้แก้ไข host/user/password ที่เดียว
 * ตอน deploy ขึ้นเซิร์ฟเวอร์จริงได้ง่าย ไม่ต้องไล่แก้ทุกไฟล์
 *
 * ใช้ PDO แทน mysqli เพราะ:
 * 1) รองรับ Prepared Statements ป้องกัน SQL Injection ในตัว
 * 2) จัดการ error ด้วย Exception ได้สะดวกกว่า
 * ----------------------------------------------------------
 */

// ค่าตั้งต้นสำหรับพัฒนาบนเครื่อง (local) — ตอน deploy จริงให้แก้ค่า
// เหล่านี้ตามเซิร์ฟเวอร์ที่ใช้งานจริง (เช่น ค่าจาก hosting ที่เช่า)
define('DB_HOST', 'localhost');
define('DB_NAME', 'logchokudomsub');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

/**
 * getDbConnection()
 * คืนค่า PDO object ที่เชื่อมต่อฐานข้อมูลแล้ว
 * ถ้าเชื่อมต่อไม่สำเร็จ จะโยน Exception ออกมา (ให้ไฟล์ที่เรียกใช้
 * เป็นคนจัดการว่าจะแสดงข้อความอะไรให้ผู้ใช้เห็น)
 */
function getDbConnection(): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;

    $options = [
        // โยน Exception เมื่อ query ผิดพลาด แทนที่จะคืนค่า false เฉยๆ
        // ทำให้ debug ง่ายกว่า และกันไม่ให้โค้ดทำงานต่อทั้งที่ query พัง
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,

        // ให้ query ที่ SELECT มาคืนเป็น associative array (['name' => ...])
        // แทนที่จะได้ทั้ง index array และ associative array ปนกัน (ค่า default)
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

        // ปิดการจำลอง prepared statement ของ PHP เอง ให้ MySQL เป็นคน
        // เตรียม query จริงๆ ปลอดภัยกว่าและเร็วกว่าเวลารันซ้ำหลายครั้ง
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    return new PDO($dsn, DB_USER, DB_PASS, $options);
}
