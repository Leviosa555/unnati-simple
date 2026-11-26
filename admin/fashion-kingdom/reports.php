<?php
/**
 * Fashion Kingdom: Monthly Production & Inward Reports
 * Single Purpose: Simple monthly summary table + clear visual metrics.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

// Current month stats
$currentMonthStr = date('F Y');
$monthProd = db()->fetchOne("
    SELECT COUNT(*) AS total_batches,
           COALESCE(SUM(units_produced), 0) AS total_garments,
           COALESCE(SUM(total_fabric_meters), 0) AS total_meters
    FROM material_consumptions
    WHERE MONTH(production_date) = MONTH(NOW()) AND YEAR(production_date) = YEAR(NOW())
");

$monthInward = db()->fetchOne("
    SELECT COUNT(*) AS total_bills,
           COALESCE(SUM(total_amount), 0) AS total_spent
    FROM purchases
    WHERE status = 'active' AND MONTH(purchase_date) = MONTH(NOW()) AND YEAR(purchase_date) = YEAR(NOW())
");

// Monthly historical breakdown (past 6 months)
$monthlyHistory = db()->fetchAll("
    SELECT DATE_FORMAT(production_date, '%Y-%m') AS ym,
           DATE_FORMAT(production_date, '%b %Y') AS month_label,
           COUNT(*) AS batches,
           COALESCE(SUM(units_produced), 0) AS units,
           COALESCE(SUM(total_fabric_meters), 0) AS meters
    FROM material_consumptions
    GROUP BY ym
    ORDER BY ym DESC
    LIMIT 6
");

$pageTitle  = 'Monthly Reports';
$activePage = 'fk_reports';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Monthly Reports']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-chart-line text-primary mr-2"></i>Monthly Reports</h1>
    <p class="page-subtitle">Production output, cloth consumption &amp; inward spend summary for <?= $currentMonthStr ?></p>
  </div>
  <div>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/index.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Home</a>
  </div>
</div>

<!-- 4 Key Month Numbers -->
<div class="stats-grid mb-4" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:14px">
  <div class="stat-card stat-card-primary">
    <div class="stat-icon"><i class="fas fa-tshirt"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($monthProd['total_garments'] ?? 0) ?> pcs</div>
      <div class="stat-label">Garments Cut This Month</div>
    </div>
  </div>

  <div class="stat-card stat-card-info">
    <div class="stat-icon"><i class="fas fa-ruler-combined"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($monthProd['total_meters'] ?? 0, 1) ?> m</div>
      <div class="stat-label">Fabric Consumed (Meters)</div>
    </div>
  </div>

  <div class="stat-card stat-card-success">
    <div class="stat-icon"><i class="fas fa-coins"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= formatCurrency($monthInward['total_spent'] ?? 0) ?></div>
      <div class="stat-label">Material Inward Spend</div>
    </div>
  </div>

  <div class="stat-card stat-card-secondary">
    <div class="stat-icon"><i class="fas fa-layer-group"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($monthProd['total_batches'] ?? 0) ?></div>
      <div class="stat-label">Production Batches Logged</div>
    </div>
  </div>
</div>

<!-- Monthly Production History Table -->
<div class="card p-4 mb-4">
  <h3 style="font-size:1.05rem;font-weight:700;color:#0f172a;margin-bottom:16px">Monthly Production Trend</h3>
  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>Month</th>
          <th class="text-center">Batches Cut</th>
          <th class="text-center">Total Garments</th>
          <th class="text-right">Cloth Used (Meters)</th>
          <th style="min-width:180px">Output Gauge</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($monthlyHistory)): ?>
        <tr>
          <td colspan="5" class="text-center text-muted py-5">
            <i class="fas fa-chart-bar" style="font-size:2.5rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No production history recorded yet</h5>
            <p class="text-sm">Log your first batch cutting under Record Production to see monthly trends.</p>
          </td>
        </tr>
        <?php else: ?>
        <?php 
        $maxUnits = 1;
        foreach ($monthlyHistory as $mh) {
          if ($mh['units'] > $maxUnits) $maxUnits = $mh['units'];
        }
        foreach ($monthlyHistory as $mh):
          $pct = min(100, round(($mh['units'] / $maxUnits) * 100));
        ?>
        <tr>
          <td><strong style="color:#0f172a"><?= e($mh['month_label']) ?></strong></td>
          <td class="text-center"><span class="badge badge-light"><?= (int)$mh['batches'] ?> batches</span></td>
          <td class="text-center font-weight-bold" style="color:#2563eb;font-size:0.95rem"><?= number_format($mh['units']) ?> pcs</td>
          <td class="text-right font-weight-bold"><?= number_format($mh['meters'], 1) ?> m</td>
          <td>
            <div style="background:#e2e8f0;border-radius:6px;height:12px;overflow:hidden;width:100%">
              <div style="background:#3b82f6;height:100%;width:<?= $pct ?>%;border-radius:6px"></div>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
