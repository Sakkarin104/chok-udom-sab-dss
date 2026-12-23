<?php
/**
 * includes/production_model_functions.php
 * ----------------------------------------------------------
 * ฟังก์ชันล้วน (pure functions) สำหรับหน้าจำลองการผลิตและการขาย
 * (public/production-simulator.php) — ไม่มี SQL และไม่มี HTML ในไฟล์นี้
 * รับ/คืนค่าเป็น array หรือ scalar ธรรมดา
 * ----------------------------------------------------------
 */

/** หาร a/b แบบปลอดภัย — คืน null ถ้า b เป็น 0 (กันหารด้วย 0 แทนที่จะพังหรือได้ INF) */
function safeRatio(float $numerator, float $denominator): ?float
{
    if ($denominator == 0.0) {
        return null;
    }
    return $numerator / $denominator;
}

/**
 * leastSquaresRegression()
 * linear regression แบบ least squares พร้อม intercept จาก $x, $y (array ความยาว
 * เท่ากัน) คืนค่า ['a' => intercept, 'b' => slope, 'r_squared' => float, 'n' => int]
 * ถ้าข้อมูลน้อยกว่า 2 จุด หรือค่า x เหมือนกันหมด (หาความชันไม่ได้) จะได้ b = 0.0
 * และ a = ค่าเฉลี่ยของ y (เส้นแนวนอน) r_squared = 0.0
 */
function leastSquaresRegression(array $x, array $y): array
{
    $n = count($x);
    if ($n === 0) {
        return ['a' => 0.0, 'b' => 0.0, 'r_squared' => 0.0, 'n' => 0];
    }

    $meanX = array_sum($x) / $n;
    $meanY = array_sum($y) / $n;

    $sumXY = 0.0;
    $sumXX = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dx = (float) $x[$i] - $meanX;
        $dy = (float) $y[$i] - $meanY;
        $sumXY += $dx * $dy;
        $sumXX += $dx * $dx;
    }

    if ($n < 2 || $sumXX == 0.0) {
        return ['a' => $meanY, 'b' => 0.0, 'r_squared' => 0.0, 'n' => $n];
    }

    $b = $sumXY / $sumXX;
    $a = $meanY - $b * $meanX;

    $ssRes = 0.0;
    $ssTot = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $predicted = $a + $b * (float) $x[$i];
        $ssRes += ((float) $y[$i] - $predicted) ** 2;
        $ssTot += ((float) $y[$i] - $meanY) ** 2;
    }
    $rSquared = $ssTot > 0.0 ? max(0.0, 1 - $ssRes / $ssTot) : 0.0;

    return ['a' => $a, 'b' => $b, 'r_squared' => $rSquared, 'n' => $n];
}

/** ทำนายค่าตามเส้นถดถอยเชิงเส้น a + b*x (ไม่ปัดเศษ ไม่ตัดค่าติดลบ — ผู้เรียกตัดสินใจเอง) */
function predictLinear(float $a, float $b, float $x): float
{
    return $a + $b * $x;
}

/**
 * simulateWeek()
 * จำลองผลของสัปดาห์ 1 สัปดาห์ จากปัจจัยที่ผู้ใช้กรอก ($input) อัตราที่ระบบเรียนรู้
 * ($rates) ราคาขายเฉลี่ยของสินค้าที่ไม่ได้ถามราคาในฟอร์ม ($avgPrices) และต้นทุน
 * ที่เรียนรู้ ($costs) คืนค่าทุกตัวเลขที่หน้าเว็บต้องใช้แสดงผล
 *
 * $input: ['received','whole_order','whole_price','water_price','meat_price']
 * $rates: ['water_a','water_b','meat_a','meat_b','shell_per_cracked',
 *          'skin_per_meat','dried_meat_per_cracked','husk_trucks_per_peeled']
 * $avgPrices: ['shell','husk','dried_meat','skin']
 * $costs: ['coconut_per_unit','peeling_per_unit','bag_per_unit','ice_fuel_per_week']
 */
function simulateWeek(array $input, array $rates, array $avgPrices, array $costs): array
{
    $received = max(0.0, (float) $input['received']);
    $wholeOrder = max(0.0, (float) $input['whole_order']);
    $wholePrice = max(0.0, (float) $input['whole_price']);
    $waterPrice = max(0.0, (float) $input['water_price']);
    $meatPrice = max(0.0, (float) $input['meat_price']);

    $wholeSoldCount = min($wholeOrder, $received);
    $processCount = $received - $wholeSoldCount;
    $peeledCount = $received; // รับมาเท่าไหร่ปลอกหมดตามกระบวนการจริง

    $waterBags = max(0.0, predictLinear($rates['water_a'], $rates['water_b'], $processCount));
    $meatKg = max(0.0, predictLinear($rates['meat_a'], $rates['meat_b'], $processCount));
    $shellKg = $processCount * $rates['shell_per_cracked'];
    $skinKg = $meatKg * $rates['skin_per_meat'];
    $driedMeatKg = $processCount * $rates['dried_meat_per_cracked'];
    $huskTrucks = $peeledCount * $rates['husk_trucks_per_peeled'];

    $revenue = [
        'whole_coconut' => $wholeSoldCount * $wholePrice,
        'water' => $waterBags * $waterPrice,
        'meat' => $meatKg * $meatPrice,
        'shell' => $shellKg * $avgPrices['shell'],
        'husk' => $huskTrucks * $avgPrices['husk'],
        'dried_meat' => $driedMeatKg * $avgPrices['dried_meat'],
        'skin' => $skinKg * $avgPrices['skin'],
    ];
    $totalRevenue = array_sum($revenue);

    $cost = [
        'coconut' => $received * $costs['coconut_per_unit'],
        'peeling' => $peeledCount * $costs['peeling_per_unit'],
        'water_bags' => $waterBags * $costs['bag_per_unit'],
        'ice_fuel' => $costs['ice_fuel_per_week'],
    ];
    $totalCost = array_sum($cost);

    return [
        'whole_sold_count' => $wholeSoldCount,
        'process_count' => $processCount,
        'peeled_count' => $peeledCount,
        'water_bags' => $waterBags,
        'meat_kg' => $meatKg,
        'shell_kg' => $shellKg,
        'skin_kg' => $skinKg,
        'dried_meat_kg' => $driedMeatKg,
        'husk_trucks' => $huskTrucks,
        'revenue' => $revenue,
        'total_revenue' => $totalRevenue,
        'cost' => $cost,
        'total_cost' => $totalCost,
        'profit' => $totalRevenue - $totalCost,
    ];
}

/**
 * compareWholeVsProcess()
 * เทียบรายรับต่อมะพร้าว 1 ลูก ระหว่าง "ขายทั้งลูก" กับ "แปรรูป" — ฝั่งแปรรูปใช้
 * อัตราเฉลี่ยต่อลูก (ค่า Z: น้ำ/เนื้อขาวจากจุดเฉาะเฉลี่ย + กะลา/ผิว/เนื้อแห้ง
 * จากยอดสะสม) ชุดเดียวกับที่ส่วน "วางแผนจากเป้ากำไร" ใช้ (planMonthlyProduction())
 * ไม่ใช่ slope b ของเส้นถดถอยตรงๆ — เพื่อไม่ให้สองส่วนสรุปขัดกัน (b บอกการ
 * เปลี่ยนแปลงต่อการเฉาะเพิ่ม 1 ลูก ซึ่งอาจสูงเกินจริงเมื่อ intercept ติดลบ)
 * ต้นทุนมะพร้าว/ค่าปลอกเท่ากันทั้งสองทาง จึงตัดออกจากรายรับได้ แต่ฟังก์ชันนี้
 * คืนค่ากำไรที่หักต้นทุนนั้นแล้วให้ด้วย (ต่อสำหรับแสดงผล)
 *
 * $rates: ['water_bags_per_coconut','meat_kg_per_coconut' (ค่า Z เดียวกับที่ใช้
 *          ในส่วนวางแผนจากเป้ากำไร), 'shell_per_cracked','skin_per_meat',
 *          'dried_meat_per_cracked']
 * $avgPrices: ['shell','husk','dried_meat','skin']
 * $costPerUnit: ต้นทุนมะพร้าว+ค่าปลอกต่อลูก (เท่ากันทั้งสองทาง)
 * คืนค่า ['whole_profit_per_unit','process_profit_per_unit','difference',
 *   'whole_profit_per_unit_net','process_profit_per_unit_net' (หักต้นทุนต่อลูกแล้ว),
 *   'breakeven_meat_price_vs_whole' (ราคาที่ทำให้แปรรูป=ขายทั้งลูก),
 *   'breakeven_meat_price_no_loss' (ราคาที่ทำให้แปรรูปไม่ขาดทุน) — float หรือ null
 *   ถ้าคำนวณไม่ได้]
 */
function compareWholeVsProcess(
    array $rates,
    array $avgPrices,
    float $bagCostPerUnit,
    float $costPerUnit,
    float $wholePrice,
    float $waterPrice,
    float $meatPrice
): array {
    $waterBagsPerCoconut = $rates['water_bags_per_coconut'];
    $meatKgPerCoconut = $rates['meat_kg_per_coconut'];
    $skinKgPerCoconut = $meatKgPerCoconut * $rates['skin_per_meat'];

    $wholeProfitPerUnit = $wholePrice;

    $processRevenuePerUnit =
        $waterBagsPerCoconut * $waterPrice
        + $meatKgPerCoconut * $meatPrice
        + $rates['shell_per_cracked'] * $avgPrices['shell']
        + $rates['dried_meat_per_cracked'] * $avgPrices['dried_meat']
        + $skinKgPerCoconut * $avgPrices['skin'];
    $bagCostPerCoconut = $waterBagsPerCoconut * $bagCostPerUnit;
    $processProfitPerUnit = $processRevenuePerUnit - $bagCostPerCoconut;

    // จุดคุ้มทุนราคาเนื้อขาว: processRevenuePerUnit(meatPrice) = fixedPart + meatCoefficient*meatPrice
    // ที่ราคาน้ำ/ราคาอื่นคงที่ตามที่กรอก -> แก้หา meatPrice ที่ทำให้เท่ากับเป้าที่ต้องการ
    $meatCoefficient = $meatKgPerCoconut * (1 + $rates['skin_per_meat']);
    $fixedPart =
        $waterBagsPerCoconut * $waterPrice
        - $bagCostPerCoconut
        + $rates['shell_per_cracked'] * $avgPrices['shell']
        + $rates['dried_meat_per_cracked'] * $avgPrices['dried_meat'];
    $breakevenMeatPriceVsWhole = $meatCoefficient != 0.0
        ? ($wholePrice - $fixedPart) / $meatCoefficient
        : null;
    $breakevenMeatPriceNoLoss = $meatCoefficient != 0.0
        ? ($costPerUnit - $fixedPart) / $meatCoefficient
        : null;

    return [
        'whole_profit_per_unit' => $wholeProfitPerUnit,
        'process_profit_per_unit' => $processProfitPerUnit,
        'difference' => $wholeProfitPerUnit - $processProfitPerUnit,
        'whole_profit_per_unit_net' => $wholeProfitPerUnit - $costPerUnit,
        'process_profit_per_unit_net' => $processProfitPerUnit - $costPerUnit,
        'breakeven_meat_price_vs_whole' => $breakevenMeatPriceVsWhole,
        'breakeven_meat_price_no_loss' => $breakevenMeatPriceNoLoss,
    ];
}

/**
 * planMonthlyProduction()
 * วางแผนจากเป้ากำไร — หาจำนวนมะพร้าวต่อเดือน (N) ที่น้อยที่สุดที่ทำให้กำไรถึงเป้า
 * ใช้อัตรา/ราคา/ต้นทุนชุดเดียวกับที่หน้าเว็บคำนวณไว้แล้ว (ผู้เรียกส่งเข้ามา ไม่มีการ
 * ดึง/คำนวณอัตราใหม่ในฟังก์ชันนี้)
 *
 * กฎการแบ่งขายทั้งลูก/แปรรูปต่อเดือน: W = min(ผู้ซื้อทั้งลูกรับ/สัปดาห์ x สัปดาห์,
 * 40% ของ N) — เหมือนกฎที่ใช้สร้างข้อมูล — ทำให้กำไรเป็นฟังก์ชันเชิงเส้นแบบ
 * "หักมุม" ของ N สองช่วง (ช่วงที่ 40% ยังไม่ถึงยอดสั่ง / ช่วงที่สั่งเต็มแล้ว)
 * ต่อเนื่องกันที่จุดหักมุม $kinkN จึงแก้ทีละช่วงแล้วเลือกช่วงที่ตรงกับเป้า
 *
 * $prices: ['whole','water','meat'] ราคาที่ผู้ใช้กรอก
 * $rates: ['water_bags_per_coconut','meat_kg_per_coconut' (ค่า Z ของทั้งสองสมการ
 *          — ไม่ใช่ slope b ตรงๆ), 'shell_per_cracked','skin_per_meat',
 *          'dried_meat_per_cracked','husk_trucks_per_peeled']
 * $avgPrices: ['shell','husk','dried_meat','skin']
 * $costs: ['coconut_per_unit','peeling_per_unit','bag_per_unit','ice_fuel_per_week']
 */
function planMonthlyProduction(
    float $targetProfit,
    int $weeks,
    float $wholeOrderPerWeek,
    array $prices,
    array $rates,
    array $avgPrices,
    array $costs
): array {
    $waterBagsPerCoconut = $rates['water_bags_per_coconut'];
    $meatKgPerCoconut = $rates['meat_kg_per_coconut'];
    $skinKgPerCoconut = $meatKgPerCoconut * $rates['skin_per_meat'];

    $processRevenuePerUnit =
        $waterBagsPerCoconut * $prices['water']
        + $meatKgPerCoconut * $prices['meat']
        + $rates['shell_per_cracked'] * $avgPrices['shell']
        + $skinKgPerCoconut * $avgPrices['skin']
        + $rates['dried_meat_per_cracked'] * $avgPrices['dried_meat']
        - $waterBagsPerCoconut * $costs['bag_per_unit'];
    $huskRevenuePerPeeled = $rates['husk_trucks_per_peeled'] * $avgPrices['husk'];
    $costPerUnit = $costs['coconut_per_unit'] + $costs['peeling_per_unit'];
    $fixedCostPerMonth = $costs['ice_fuel_per_week'] * $weeks;

    $orderWeeks = $wholeOrderPerWeek * $weeks;
    $kinkN = $orderWeeks > 0 ? $orderWeeks / 0.4 : 0.0; // N ที่ 40% ของ N พอดีเท่ากับยอดสั่งทั้งเดือน

    // กำไร = slope*N + intercept สองช่วง ต่อเนื่องกันที่ kinkN
    // ช่วง N >= kinkN: ขายทั้งลูกเต็มยอดสั่งแล้ว (คงที่) ส่วนที่เพิ่มทั้งหมดไปแปรรูป
    $slopeA = $processRevenuePerUnit + $huskRevenuePerPeeled - $costPerUnit;
    $interceptA = $orderWeeks * ($prices['whole'] - $processRevenuePerUnit) - $fixedCostPerMonth;
    // ช่วง N < kinkN: แบ่ง 40/60 ทุกลูกที่เพิ่ม
    $slopeB = 0.4 * $prices['whole'] + 0.6 * $processRevenuePerUnit + $huskRevenuePerPeeled - $costPerUnit;
    $interceptB = -$fixedCostPerMonth;

    $profitAtKink = $slopeA * $kinkN + $interceptA;

    $feasible = true;
    $maxAchievableProfit = null;
    $requiredN = null;

    if ($profitAtKink >= $targetProfit) {
        // ถึงเป้าได้ก่อนยอดสั่งทั้งลูกจะเต็ม — แก้ในช่วง B
        if ($slopeB > 0) {
            $requiredN = ($targetProfit - $interceptB) / $slopeB;
        } else {
            $requiredN = $interceptB >= $targetProfit ? 0.0 : $kinkN;
        }
        $requiredN = max(0.0, min($requiredN, $kinkN));
    } else {
        // ต้องขายทั้งลูกเต็มยอดสั่ง (N >= kinkN) แล้วเพิ่มส่วนแปรรูป — แก้ในช่วง A
        if ($slopeA > 0) {
            $requiredN = ($targetProfit - $interceptA) / $slopeA;
            $requiredN = max($requiredN, $kinkN);
        } else {
            // แปรรูปเพิ่มไม่ทำให้กำไรเพิ่มอีกแล้ว (หรือลดลง) และขายทั้งลูกก็เต็มยอดสั่งแล้ว
            // ที่ kinkN คือกำไรสูงสุดที่ทำได้ที่ราคานี้
            $feasible = false;
            $maxAchievableProfit = $profitAtKink;
            $requiredN = $kinkN;
        }
    }

    $requiredN = ceil(max(0.0, $requiredN));
    $wholeSold = min($orderWeeks, 0.4 * $requiredN);
    $processCount = $requiredN - $wholeSold;

    $waterBags = $processCount * $waterBagsPerCoconut;
    $meatKg = $processCount * $meatKgPerCoconut;
    $shellKg = $processCount * $rates['shell_per_cracked'];
    $skinKg = $meatKg * $rates['skin_per_meat'];
    $driedMeatKg = $processCount * $rates['dried_meat_per_cracked'];
    $huskTrucks = $requiredN * $rates['husk_trucks_per_peeled'];

    $revenue = [
        'whole_coconut' => $wholeSold * $prices['whole'],
        'water' => $waterBags * $prices['water'],
        'meat' => $meatKg * $prices['meat'],
        'shell' => $shellKg * $avgPrices['shell'],
        'husk' => $huskTrucks * $avgPrices['husk'],
        'dried_meat' => $driedMeatKg * $avgPrices['dried_meat'],
        'skin' => $skinKg * $avgPrices['skin'],
    ];
    $totalRevenue = array_sum($revenue);
    $cost = [
        'coconut' => $requiredN * $costs['coconut_per_unit'],
        'peeling' => $requiredN * $costs['peeling_per_unit'],
        'water_bags' => $waterBags * $costs['bag_per_unit'],
        'ice_fuel' => $fixedCostPerMonth,
    ];
    $totalCost = array_sum($cost);

    return [
        'feasible' => $feasible,
        'max_achievable_profit' => $maxAchievableProfit,
        'required_n_month' => $requiredN,
        'whole_sold_month' => $wholeSold,
        'process_count_month' => $processCount,
        'water_bags' => $waterBags,
        'meat_kg' => $meatKg,
        'shell_kg' => $shellKg,
        'skin_kg' => $skinKg,
        'dried_meat_kg' => $driedMeatKg,
        'husk_trucks' => $huskTrucks,
        'revenue' => $revenue,
        'total_revenue' => $totalRevenue,
        'cost' => $cost,
        'total_cost' => $totalCost,
        'profit' => $totalRevenue - $totalCost,
    ];
}

/**
 * planAlternativesAtFixedN()
 * ถ้าตรึงจำนวนมะพร้าวต่อเดือนไว้ที่ $fixedN (เช่น เท่าค่าเฉลี่ยต่อสัปดาห์ในอดีต x
 * สัปดาห์) หาว่าต้อง "ราคาเนื้อขาว" (ตรึงยอดสั่งทั้งลูกตามที่กรอก) หรือ
 * "ผู้ซื้อทั้งลูกรับต่อสัปดาห์" (ตรึงราคาเนื้อขาวตามที่กรอก) เท่าไรจึงถึงเป้า
 * แก้ทีละตัวแปร ตัวอื่นคงที่ตามที่กรอกในฟอร์ม — ใช้อัตรา/ราคา/ต้นทุนชุดเดียวกับ
 * planMonthlyProduction()
 */
function planAlternativesAtFixedN(
    float $targetProfit,
    float $fixedN,
    int $weeks,
    float $wholeOrderPerWeek,
    array $prices,
    array $rates,
    array $avgPrices,
    array $costs
): array {
    $waterBagsPerCoconut = $rates['water_bags_per_coconut'];
    $meatKgPerCoconut = $rates['meat_kg_per_coconut'];
    $skinKgPerCoconut = $meatKgPerCoconut * $rates['skin_per_meat'];
    $huskRevenuePerPeeled = $rates['husk_trucks_per_peeled'] * $avgPrices['husk'];
    $costPerUnit = $costs['coconut_per_unit'] + $costs['peeling_per_unit'];
    $fixedCostPerMonth = $costs['ice_fuel_per_week'] * $weeks;

    $orderWeeks = $wholeOrderPerWeek * $weeks;
    $wholeSoldAtEnteredOrder = min($orderWeeks, 0.4 * $fixedN);
    $processAtEnteredOrder = $fixedN - $wholeSoldAtEnteredOrder;

    // --- ก: ราคาเนื้อขาวต้องถึงเท่าไร (ตรึงยอดสั่งทั้งลูกตามที่กรอก) ---
    $processRevenuePerUnitExcludingMeat =
        $waterBagsPerCoconut * $prices['water']
        + $rates['shell_per_cracked'] * $avgPrices['shell']
        + $skinKgPerCoconut * $avgPrices['skin']
        + $rates['dried_meat_per_cracked'] * $avgPrices['dried_meat']
        - $waterBagsPerCoconut * $costs['bag_per_unit'];
    $profitWithoutMeatRevenue =
        $wholeSoldAtEnteredOrder * $prices['whole']
        + $processAtEnteredOrder * $processRevenuePerUnitExcludingMeat
        + $fixedN * $huskRevenuePerPeeled
        - $fixedN * $costPerUnit
        - $fixedCostPerMonth;
    $meatRevenueCoefficient = $processAtEnteredOrder * $meatKgPerCoconut;
    $requiredMeatPrice = $meatRevenueCoefficient > 0
        ? max(0.0, ($targetProfit - $profitWithoutMeatRevenue) / $meatRevenueCoefficient)
        : null;

    // --- ข: ผู้ซื้อทั้งลูกต้องรับต่อสัปดาห์เท่าไร (ตรึงราคาเนื้อขาวตามที่กรอก) ---
    $processRevenuePerUnitFull = $processRevenuePerUnitExcludingMeat + $meatKgPerCoconut * $prices['meat'];
    $profitIfAllProcessed =
        $fixedN * $processRevenuePerUnitFull
        + $fixedN * $huskRevenuePerPeeled
        - $fixedN * $costPerUnit
        - $fixedCostPerMonth;
    $wholeVsProcessCoefficient = $prices['whole'] - $processRevenuePerUnitFull;
    $maxWholeAllowed = 0.4 * $fixedN;

    $requiredWholePerWeek = null;
    $wholeAloneInsufficient = false;
    if ($wholeVsProcessCoefficient > 0) {
        $wholeNeeded = max(0.0, ($targetProfit - $profitIfAllProcessed) / $wholeVsProcessCoefficient);
        if ($wholeNeeded > $maxWholeAllowed) {
            $wholeAloneInsufficient = true;
        }
        $requiredWholePerWeek = $weeks > 0 ? $wholeNeeded / $weeks : null;
    } elseif ($profitIfAllProcessed >= $targetProfit) {
        $requiredWholePerWeek = 0.0;
    } else {
        $wholeAloneInsufficient = true;
    }

    return [
        'fixed_n' => $fixedN,
        'required_meat_price' => $requiredMeatPrice,
        'required_whole_per_week' => $requiredWholePerWeek,
        'whole_alone_insufficient' => $wholeAloneInsufficient,
        'max_whole_allowed_per_week' => $weeks > 0 ? $maxWholeAllowed / $weeks : 0.0,
    ];
}
