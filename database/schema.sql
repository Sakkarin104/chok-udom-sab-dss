-- ============================================================
-- ระบบ DSS ล๊งโชคอุดมทรัพย์ (มะพร้าว)
-- schema.sql — โครงสร้างฐานข้อมูลฉบับสมบูรณ์
-- ============================================================
-- แนวคิดหลักในการออกแบบ (อ่านก่อนแก้ไขอะไร):
--
-- 1) มะพร้าวจากหลายสวนถูกกองรวมกันตั้งแต่ขนมาลงล๊ง ไม่สามารถ
--    ตามรอยได้ว่าเนื้อ/น้ำ/กะลาแต่ละหน่วยมาจากสวนไหน
--    ดังนั้นฐานข้อมูลแบ่งเป็น 2 ชั้นที่เชื่อมกันแบบหลวมๆ:
--      ชั้น A = ข้อมูลสวน (ใช้เป็นข้อมูลอ้างอิง/ต้นทุนขาเข้า)
--      ชั้น B = ข้อมูลการผลิตรายวัน (รวมทั้งล๊ง ไม่แยกสวน)
--    ตารางในชั้น A และชั้น B จึงไม่มี FK เชื่อมกันโดยตรง
--
-- 2) การขายแต่ละผลิตภัณฑ์มีผู้ซื้อคนละเจ้า หน่วยขายคนละแบบ
--    รอบราคา/รอบจ่ายเงินก็ไม่เหมือนกัน จึงแยกเป็นคนละตาราง
--    ต่อผู้ซื้อ แทนที่จะทำตาราง "ราคาสินค้า" รวมศูนย์ตารางเดียว
--
-- 3) production_days เป็นแกนกลาง (anchor) ของข้อมูลการผลิต
--    รองรับกรณี "บางวัน/บางสัปดาห์ไม่ได้ทำงาน" แบบไม่มี pattern
--    ตายตัว โดยไม่ auto-generate แถวล่วงหน้า บันทึกเฉพาะวันที่
--    เกิดขึ้นจริงเท่านั้น
-- ============================================================

CREATE DATABASE IF NOT EXISTS logchokudomsub
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE logchokudomsub;

-- ============================================================
-- กลุ่ม A: ข้อมูลสวน (Supplier / Master Data)
-- ใช้เป็นข้อมูลอ้างอิงคุณภาพสวน + ต้นทุนขาเข้า
-- ไม่ผูกกับข้อมูลการผลิตรายวันโดยตรง
-- ============================================================

-- สวน (ผู้ส่งมะพร้าวให้เรา ไม่ใช่ลูกค้าที่เราขายของให้)
CREATE TABLE gardens (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(255) NOT NULL,
    -- ค่าประมาณผลผลิต/คุณภาพ เป็น "ค่าอ้างอิง" ไม่ได้ derive จาก
    -- ข้อมูลการผลิตจริง (เพราะมะพร้าวถูกกองรวมกันหลังรับเข้ามา)
    avg_daily_yield_normal   DECIMAL(6,1) NULL COMMENT 'ผลผลิตเฉลี่ย/วัน ช่วงมะพร้าวดก (ลูก)',
    avg_daily_yield_low      DECIMAL(6,1) NULL COMMENT 'ผลผลิตเฉลี่ย/วัน ช่วงขาดคอ (ลูก)',
    expected_defect_rate     DECIMAL(5,2) NULL COMMENT 'อัตราของเสียโดยประมาณ เช่น 6.00 = 6%',
    notes               TEXT NULL,
    -- ข้อมูลติดต่อของสวน (เพิ่มทีหลังด้วย database/migration_garden_contact.sql)
    contact_name        VARCHAR(100) NULL COMMENT 'ชื่อผู้ติดต่อ',
    phone               VARCHAR(50) NULL COMMENT 'เบอร์โทร (เก็บเป็นข้อความ รองรับหลายเบอร์)',
    address             TEXT NULL COMMENT 'ที่อยู่',
    pickup_note         TEXT NULL COMMENT 'วิธีไปรับ/จุดสังเกต',
    created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ชื่อเรียกอื่นของสวนเดียวกัน (กันปัญหาพ่อจดชื่อสลับ เช่น "ป้าคิด" / "พี่เสก")
CREATE TABLE garden_aliases (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    garden_id   INT NOT NULL,
    alias_name  VARCHAR(255) NOT NULL,
    FOREIGN KEY (garden_id) REFERENCES gardens(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ประวัติการไปรับมะพร้าวจากสวน (1 แถว = 1 ครั้งที่ไปขึ้น/รับของจากสวนนั้น)
-- เก็บอัตราค่าใช้จ่ายไว้ในแถวเองทุกครั้ง (snapshot) เผื่ออัตราเปลี่ยนในอนาคต
-- ประวัติเก่าจะไม่ถูกกระทบ
CREATE TABLE garden_deliveries (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    garden_id               INT NOT NULL,
    delivery_date           DATE NOT NULL,

    -- ต้นทุนก้อนที่ 1: ค่าแรงคนขึ้น ผูกกับ "จำนวนต้น" ไม่ผูกกับสวน
    tree_count              INT NULL COMMENT 'จำนวนต้นที่ขึ้นในครั้งนี้',
    tree_labor_rate         DECIMAL(6,2) NOT NULL DEFAULT 20.00 COMMENT 'บาท/ต้น (ค่าแรงคนขึ้น)',

    -- ต้นทุนก้อนที่ 2: ค่าซื้อ+ค่าขน ผูกกับ "จำนวนลูก" และผูกกับสวนนี้โดยตรง
    coconut_count           INT NULL COMMENT 'จำนวนลูกที่ซื้อจากสวนนี้ในครั้งนี้',
    coconut_price_rate      DECIMAL(6,2) NOT NULL DEFAULT 3.00 COMMENT 'บาท/ลูก ราคาซื้อจากเจ้าของสวน',
    coconut_carry_rate      DECIMAL(6,2) NOT NULL DEFAULT 1.00 COMMENT 'บาท/ลูก ค่าขนมาให้ขึ้นรถ',

    notes                   TEXT NULL,
    created_at              TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (garden_id) REFERENCES gardens(id) ON DELETE RESTRICT
) ENGINE=InnoDB;
-- หมายเหตุ: ต้นทุนรวมของแถวนี้ = tree_count*tree_labor_rate
--           + coconut_count*(coconut_price_rate+coconut_carry_rate)
--           คำนวณในชั้นแอปพลิเคชัน ไม่เก็บเป็นคอลัมน์สำเร็จรูป
--           เพื่อความยืดหยุ่นเวลาต้อง audit ย้อนหลัง

-- ============================================================
-- กลุ่ม B: การผลิตรายวัน (Daily Operations)
-- นับรวมทั้งล๊ง ไม่แยกสวน — ทุกตารางผูกกับ production_days
-- ============================================================

-- วันดำเนินงาน เป็นแกนกลางของข้อมูลทั้งหมดในกลุ่มนี้
-- บันทึกเฉพาะวันที่มีการทำงานจริง ไม่ auto-generate ล่วงหน้า
CREATE TABLE production_days (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    work_date       DATE NOT NULL UNIQUE,
    is_working_day  BOOLEAN NOT NULL DEFAULT TRUE,
    notes           TEXT NULL
) ENGINE=InnoDB;

-- บันทึกการปลอกเปลือก — ค่าแรงคิดตามจำนวนลูก/วัน (piece-rate)
CREATE TABLE peeling_logs (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    production_day_id       INT NOT NULL,
    coconuts_peeled         INT NOT NULL,
    wage_rate_per_coconut   DECIMAL(6,2) NOT NULL DEFAULT 0.80 COMMENT 'อัตรา 100 ลูก : 80 บาท',
    notes                   TEXT NULL,
    FOREIGN KEY (production_day_id) REFERENCES production_days(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- บันทึกการคัด (หลังปลอกเสร็จ) — จุดตัดสินใจทางธุรกิจจริง:
-- ขายทั้งลูก (sell_whole) หรือเอาไปแปรรูป/เฉาะ (process)
-- (การแยกใหญ่/กลาง/เล็กตอนยังไม่ปลอก เป็นแค่การจัดกองหน้างาน
--  ไม่มีผลต่อรายได้ จึงไม่มีตารางเก็บข้อมูลขั้นนั้น)
CREATE TABLE sorting_logs (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    production_day_id   INT NOT NULL,
    sell_whole_count    INT NOT NULL DEFAULT 0 COMMENT 'จำนวนลูกที่คัดไปขายทั้งลูก',
    process_count       INT NOT NULL DEFAULT 0 COMMENT 'จำนวนลูกที่คัดไปแปรรูป(เฉาะ)',
    FOREIGN KEY (production_day_id) REFERENCES production_days(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ขายมะพร้าวทั้งลูก ให้ "เจ้า C" — มารับเองที่ล๊ง ไม่มีค่าส่ง
-- ราคาปกติคงที่กว่าฝั่งน้ำ/เนื้อ แต่เก็บเป็น field แยกเผื่อเปลี่ยน
CREATE TABLE whole_coconut_sales (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    production_day_id   INT NOT NULL,
    quantity             INT NOT NULL,
    price_per_unit       DECIMAL(6,2) NOT NULL DEFAULT 8.00,
    notes                TEXT NULL,
    FOREIGN KEY (production_day_id) REFERENCES production_days(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- บันทึกการเฉาะ — จุดที่ "ของเสีย" (น้ำเสีย/เนื้อเสีย) ถูกยืนยันจริง
-- ไม่เคยชั่ง/นับของเสียตอนเฉาะ รู้แค่ระดับ "มาก/น้อย" เชิงคุณภาพ
-- จึงเก็บเป็นข้อความ ไม่ใช่ตัวเลขที่ไม่มีอยู่จริง
CREATE TABLE cracking_logs (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    production_day_id   INT NOT NULL,
    coconuts_cracked    INT NOT NULL,
    waste_level         ENUM('none','low','normal','high') NULL
        COMMENT 'ระดับของเสียโดยความรู้สึกหน้างาน (วันแรกของสัปดาห์มักสูง)',
    notes               TEXT NULL,
    FOREIGN KEY (production_day_id) REFERENCES production_days(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- บันทึกการสี — จุดเปลี่ยนหน่วยจาก "ลูก" เป็น "กิโล"
-- สีของวันนี้ = ผลจากมะพร้าวที่เฉาะไว้เมื่อวาน (ดีเลย์ 1 วัน)
-- source_day_id ใช้ตามรอยว่าเป็นผลจากการเฉาะของวันไหน (nullable
-- เผื่อบันทึกไม่ครบ ไม่บังคับว่าต้องรู้ทุกครั้ง)
CREATE TABLE staining_logs (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    production_day_id   INT NOT NULL COMMENT 'วันที่ลงมือสี',
    source_day_id        INT NULL COMMENT 'วันที่เฉาะของล็อตนี้ (อ้างอิง production_days.id)',
    meat_kg               DECIMAL(8,2) NULL COMMENT 'เนื้อขาวที่ได้ (ก่อนแช่น้ำ ประมาณการ)',
    skin_kg_estimate      DECIMAL(8,2) NULL,
    dried_meat_waste_kg   DECIMAL(8,2) NULL COMMENT 'เนื้อเสียที่ตากไว้ในวันนี้ (ถ้ารู้)',
    notes                 TEXT NULL,
    FOREIGN KEY (production_day_id) REFERENCES production_days(id) ON DELETE CASCADE,
    FOREIGN KEY (source_day_id) REFERENCES production_days(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ============================================================
-- กลุ่ม C: การขาย/ผู้ซื้อ (Sales)
-- แยกตารางตามผู้ซื้อ เพราะหน่วยขาย/รอบราคา/รอบจ่ายเงินต่างกัน
-- ============================================================

-- เปลือก — เจ้า A: เหมาเป็นคันรถ ไม่ปรับราคา จ่ายทันที
CREATE TABLE husk_sales (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    sale_date          DATE NOT NULL,
    truck_count        INT NOT NULL DEFAULT 1,
    price_per_truck    DECIMAL(8,2) NOT NULL DEFAULT 500.00,
    notes              TEXT NULL
) ENGINE=InnoDB;

-- กะลา — เจ้า B: ชั่งกิโล ราคาปรับได้ จ่ายทันที รับซื้อ ~ทุก 2 สัปดาห์
CREATE TABLE shell_sales (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    sale_date        DATE NOT NULL,
    weight_kg        DECIMAL(8,2) NOT NULL,
    price_per_kg      DECIMAL(6,2) NOT NULL DEFAULT 4.70,
    notes            TEXT NULL
) ENGINE=InnoDB;

-- เนื้อแห้ง + ผิวแห้ง — เจ้า E: จ่ายทันทีตอนมารับ ราคารู้ตอนนั้นเลย
-- (ไม่ได้ถามล่วงหน้าเหมือนเจ้า D) รับซื้อ ~ทุก 2 สัปดาห์
CREATE TABLE dried_meat_skin_sales (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    sale_date                  DATE NOT NULL,
    dried_meat_kg               DECIMAL(8,2) NULL,
    dried_meat_price_per_kg     DECIMAL(6,2) NULL,
    skin_kg                     DECIMAL(8,2) NULL,
    skin_price_per_kg           DECIMAL(6,2) NULL,
    notes                       TEXT NULL
) ENGINE=InnoDB;

-- ราคาที่เจ้า D แจ้งล่วงหน้าทุกวันอาทิตย์ (ก่อนเริ่มทำงานสัปดาห์นั้น)
-- นี่คือ "ราคาที่รู้ล่วงหน้า" ใช้ใน goal-seeking/what-if ได้ทันที
-- ต่างจาก weekly_settlements ที่เป็นยอด "ยืนยันแล้วจริง" ตอนปลายสัปดาห์
CREATE TABLE weekly_price_quotes (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    week_start_date          DATE NOT NULL UNIQUE,
    water_price_per_bag       DECIMAL(6,2) NULL,
    meat_price_per_kg          DECIMAL(6,2) NULL,
    notes                      TEXT NULL
) ENGINE=InnoDB;

-- ยอดจริงที่เจ้า D สรุปให้ (น้ำ+เนื้อขาว) — มาช้ากว่าข้อมูลรายวัน
-- payment_status ใช้แยกว่ายังเป็น "ประมาณการ" หรือ "ยืนยัน/จ่ายแล้ว"
-- ตรงกับแนวคิด Estimate vs Actual ที่วางไว้ตั้งแต่ต้น
CREATE TABLE weekly_settlements (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    week_start_date      DATE NOT NULL,
    week_end_date         DATE NOT NULL,
    water_bags            INT NULL,
    water_revenue          DECIMAL(10,2) NULL,
    meat_kg                DECIMAL(8,2) NULL,
    meat_revenue            DECIMAL(10,2) NULL,
    payment_status          ENUM('pending','confirmed') NOT NULL DEFAULT 'pending',
    notes                   TEXT NULL
) ENGINE=InnoDB;

-- ============================================================
-- กลุ่ม D: การเงิน/เป้าหมาย (Finance & Goals)
-- ============================================================

-- ค่าใช้จ่ายเบ็ดเตล็ด (น้ำมัน/น้ำแข็ง/ถุงน้ำ/อื่นๆ)
-- ไม่ผูกกับหน่วยผลผลิต จึงเก็บเป็นรายการอิสระ ไม่คำนวณอัตโนมัติ
-- บันทึกแค่ "จ่ายจริงเท่าไหร่" พอ (สะท้อนราคาน้ำมัน ณ ขณะนั้นในตัวเอง
-- อยู่แล้ว ไม่ต้อง track ราคาน้ำมันแยก)
CREATE TABLE expenses (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    expense_date     DATE NOT NULL,
    category         ENUM('fuel','ice','bag','other') NOT NULL,
    amount           DECIMAL(8,2) NOT NULL,
    notes            TEXT NULL
) ENGINE=InnoDB;

-- เป้าหมายกำไรรายเดือน — จุดตั้งต้นของ goal-seeking
CREATE TABLE monthly_goals (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    goal_month       CHAR(7) NOT NULL UNIQUE COMMENT 'รูปแบบ YYYY-MM',
    target_profit     DECIMAL(10,2) NOT NULL,
    notes             TEXT NULL
) ENGINE=InnoDB;
