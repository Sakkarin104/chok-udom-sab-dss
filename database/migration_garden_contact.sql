-- ============================================================
-- database/migration_garden_contact.sql
-- ----------------------------------------------------------
-- เพิ่มข้อมูลติดต่อของสวน (ผู้ติดต่อ/เบอร์โทร/ที่อยู่/วิธีไปรับ)
-- ให้ตาราง gardens — ทุกคอลัมน์ใหม่เป็น NULL ได้ ไม่กระทบแถวเดิมที่มีอยู่
--
-- วิธีรัน (phpMyAdmin):
--   1) เปิด phpMyAdmin เลือกฐานข้อมูล logchokudomsub
--   2) ไปแท็บ "SQL"
--   3) วางเนื้อไฟล์นี้ทั้งหมด แล้วกด "Go"
-- รันครั้งเดียวพอ (รันซ้ำจะ error เพราะคอลัมน์มีอยู่แล้ว — ไม่เป็นอันตราย
-- กับข้อมูลเดิม แค่ ALTER ซ้ำไม่ได้)
-- ============================================================

USE logchokudomsub;

ALTER TABLE gardens
    ADD COLUMN contact_name VARCHAR(100) NULL COMMENT 'ชื่อผู้ติดต่อ' AFTER notes,
    ADD COLUMN phone        VARCHAR(50)  NULL COMMENT 'เบอร์โทร (เก็บเป็นข้อความ รองรับหลายเบอร์)' AFTER contact_name,
    ADD COLUMN address      TEXT         NULL COMMENT 'ที่อยู่' AFTER phone,
    ADD COLUMN pickup_note  TEXT         NULL COMMENT 'วิธีไปรับ/จุดสังเกต' AFTER address;
