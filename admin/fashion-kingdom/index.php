<?php
/**
 * Fashion Kingdom: Home Hub
 * Simple, friendly entry point for boutique storekeepers.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

// 3 Key Numbers
// 1. Low stock count
$lowStockCount = (int)(db()->fetchOne("
    SELECT COUNT(*) AS c 
    FROM product_variants pv 
    JOIN products p ON pv.product_id = p.id 
    WHERE pv.status = 'active' AND p.status = 'active' AND p.item_type = 'material' 
      AND pv.current_stock <= pv.min_stock_alert
")['c'] ?? 0);

// 2. This month's stock received (inward value)
$monthInwardVal = (float)(db()->fetchOne("
    SELECT COALESCE(SUM(total_amount), 0) AS total 
    FROM purchases 
    WHERE status = 'active' 
      AND MONTH(purchase_date) = MONTH(NOW()) 
      AND YEAR(purchase_date) = YEAR(NOW())
")['total'] ?? 0);

// 3. This month's production (total finished uniform/garment units)
$monthProductionUnits = (int)(db()->fetchOne("
    SELECT COALESCE(SUM(units_produced), 0) AS units 
    FROM material_consumptions 
    WHERE MONTH(production_date) = MONTH(NOW()) 
      AND YEAR(production_date) = YEAR(NOW())
")['units'] ?? 0);

$pageTitle  = 'Fashion Kingdom — Home';
$activePage = 'fk_home';
$breadcrumb = [['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'], ['label' => 'Home']];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="fk-home-hero">
  <h2>Welcome to Fashion Kingdom</h2>
  <p>Raw fabrics, garment buttons, trims inventory &amp; production management for your boutique.</p>
</div>

<!-- 3 Essential Status Numbers -->
<div class="fk-kpi-triple">
  <a href="<?= APP_URL ?>/admin/fashion-kingdom/stock.php?filter=low_stock" class="fk-kpi-card">
    <div class="fk-kpi-icon" style="background:#fef2f2;color:#dc2626">
      <i class="fas fa-exclamation-triangle"></i>
    </div>
    <div>
      <div class="fk-kpi-val" style="color:#dc2626"><?= number_format($lowStockCount) ?></div>
      <div class="fk-kpi-label"><?= $lowStockCount === 1 ? 'Item Needs Reorder' : 'Items Need Reorder' ?></div>
    </div>
  </a>

  <div class="fk-kpi-card">
    <div class="fk-kpi-icon" style="background:#ecfdf5;color:#059669">
      <i class="fas fa-truck-loading"></i>
    </div>
    <div>
      <div class="fk-kpi-val" style="color:#059669"><?= formatCurrency($monthInwardVal) ?></div>
      <div class="fk-kpi-label">Stock Received This Month</div>
    </div>
  </div>

  <a href="<?= APP_URL ?>/admin/fashion-kingdom/reports.php" class="fk-kpi-card">
    <div class="fk-kpi-icon" style="background:#eff6ff;color:#2563eb">
      <i class="fas fa-tshirt"></i>
    </div>
    <div>
      <div class="fk-kpi-val" style="color:#2563eb"><?= number_format($monthProductionUnits) ?> pcs</div>
      <div class="fk-kpi-label">Garments Cut This Month</div>
    </div>
  </a>
</div>

<!-- What do you want to do today? -->
<div class="card" style="padding:24px;border-radius:12px">
  <h3 style="font-size:1.15rem;font-weight:700;color:#0f172a;margin-bottom:18px">What do you want to do today?</h3>
  
  <div class="fk-actions-grid">
    <!-- 1. Check Stock -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/stock.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#e0e7ff;color:#4338ca">
        <i class="fas fa-boxes"></i>
      </div>
      <span class="fk-action-title">Check Stock</span>
      <span class="fk-action-desc">View all fabrics, buttons and trims currently available in store.</span>
    </a>

    <!-- 2. Receive Stock (Inward) -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_stock.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#ecfdf5;color:#059669">
        <i class="fas fa-plus-circle"></i>
      </div>
      <span class="fk-action-title">Receive Stock</span>
      <span class="fk-action-desc">Record incoming shipments, rolls or packets from mill suppliers.</span>
    </a>

    <!-- 3. Add New Material -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_material.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#fef3c7;color:#d97706">
        <i class="fas fa-tag"></i>
      </div>
      <span class="fk-action-title">Add New Material</span>
      <span class="fk-action-desc">Register a brand new fabric roll, button set, zipper, or trim item.</span>
    </a>

    <!-- 4. Record Production -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/production.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#fce7f3;color:#db2777">
        <i class="fas fa-cut"></i>
      </div>
      <span class="fk-action-title">Record Production</span>
      <span class="fk-action-desc">Log clothes cut by master tailors and auto-deduct cloth and trims.</span>
    </a>

    <!-- 5. Yield Estimator -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/estimator.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#eff6ff;color:#2563eb">
        <i class="fas fa-calculator"></i>
      </div>
      <span class="fk-action-title">Yield Estimator</span>
      <span class="fk-action-desc">Interactive calculator to see how many shirts or pants your stock can produce.</span>
    </a>

    <!-- 6. Suppliers & Bills -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/bills.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#f1f5f9;color:#475569">
        <i class="fas fa-file-invoice-dollar"></i>
      </div>
      <span class="fk-action-title">Suppliers &amp; Bills</span>
      <span class="fk-action-desc">Check mill purchase invoices, payment dues and supplier contacts.</span>
    </a>

    <!-- 7. Wastage & Scrap Audit -->
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/wastage.php" class="fk-action-btn">
      <div class="fk-action-icon" style="background:#fee2e2;color:#dc2626">
        <i class="fas fa-dumpster"></i>
      </div>
      <span class="fk-action-title">Wastage &amp; Scrap</span>
      <span class="fk-action-desc">Audit fabric damage, leftover returns &amp; tailor scrap reconciliation.</span>
    </a>
  </div>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
