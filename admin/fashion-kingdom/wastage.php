<?php
/**
 * Fashion Kingdom: Workshop Wastage & Cutting Scrap Ledger
 * Single Purpose: Audit trail of fabric and trims lost to stitching damage, cutting miscuts, mill flaws and scrap.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

// Filters
$reasonFilter = sanitize($_GET['reason'] ?? '');
$tailorFilter = sanitize($_GET['tailor'] ?? '');
$search       = sanitize($_GET['q'] ?? '');

$where = ["1=1"];
$params = [];

if ($reasonFilter !== '') {
    $where[] = "mwl.reason LIKE ?";
    $params[] = "%$reasonFilter%";
}

if ($tailorFilter !== '') {
    $where[] = "mwl.tailor_name = ?";
    $params[] = $tailorFilter;
}

if ($search !== '') {
    $where[] = "(mwl.consumption_no LIKE ? OR mwl.client_firm LIKE ? OR mwl.material_name LIKE ? OR mwl.notes LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$whereClause = implode(" AND ", $where);

// Total stats
$monthStats = db()->fetchOne("
    SELECT 
        COALESCE(SUM(wasted_qty), 0) AS month_wasted_meters,
        COUNT(*) AS log_count
    FROM material_wastage_logs
    WHERE MONTH(production_date) = MONTH(NOW()) 
      AND YEAR(production_date) = YEAR(NOW())
      AND disposition = 'scrapped'
") ?: ['month_wasted_meters' => 0, 'log_count' => 0];

$allTimeStats = db()->fetchOne("
    SELECT 
        COALESCE(SUM(wasted_qty), 0) AS total_wasted_meters,
        COALESCE(SUM(returned_qty), 0) AS total_returned_meters
    FROM material_wastage_logs
") ?: ['total_wasted_meters' => 0, 'total_returned_meters' => 0];

// Top reason
$topReason = db()->fetchOne("
    SELECT reason, COUNT(*) as c, SUM(wasted_qty) as total_qty
    FROM material_wastage_logs
    WHERE disposition = 'scrapped'
    GROUP BY reason
    ORDER BY total_qty DESC
    LIMIT 1
");

// Fetch tailors for dropdown filter
$tailors = db()->fetchAll("
    SELECT DISTINCT tailor_name 
    FROM material_wastage_logs 
    WHERE tailor_name IS NOT NULL AND tailor_name != '' 
    ORDER BY tailor_name ASC
");

// Fetch logs list
$logs = db()->fetchAll("
    SELECT 
        mwl.*,
        u.full_name AS logged_by_name
    FROM material_wastage_logs mwl
    LEFT JOIN users u ON mwl.created_by = u.id
    WHERE $whereClause
    ORDER BY mwl.production_date DESC, mwl.id DESC
", $params);

$pageTitle  = 'Workshop Wastage & Scrap Audit';
$activePage = 'fk_wastage';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Production', 'url' => APP_URL . '/admin/fashion-kingdom/production.php'],
    ['label' => 'Wastage & Scrap Log']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<style>
.kpi-metric-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 18px 20px;
  box-shadow: 0 1px 3px rgba(0,0,0,0.03);
  display: flex;
  align-items: center;
  gap: 16px;
}
.kpi-metric-icon {
  width: 48px;
  height: 48px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.35rem;
  flex-shrink: 0;
}
.kpi-metric-val {
  font-size: 1.45rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.2;
}
.kpi-metric-lbl {
  font-size: 0.78rem;
  color: #64748b;
  text-transform: uppercase;
  font-weight: 700;
  letter-spacing: 0.03em;
  margin-bottom: 2px;
}
.reason-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 0.78rem;
  font-weight: 600;
}
.reason-badge.stitching {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}
.reason-badge.cutting {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
}
.reason-badge.mill {
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}
.reason-badge.sample {
  background: #f5f3ff;
  color: #6d28d9;
  border: 1px solid #ddd6fe;
}
.reason-badge.other {
  background: #f1f5f9;
  color: #334155;
  border: 1px solid #cbd5e1;
}
</style>

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-trash-alt text-danger mr-2"></i>Workshop Wastage &amp; Scrap Audit</h1>
    <p class="page-subtitle">Track cutting losses, stitching damage &amp; mill defects with tailor accountability</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/production.php" class="btn btn-primary"><i class="fas fa-cut mr-1"></i> Production Entry</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/index.php" class="btn btn-light"><i class="fas fa-arrow-left mr-1"></i> Home</a>
  </div>
</div>

<!-- 3 KPI Summary Cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:16px;margin-bottom:24px">
  <div class="kpi-metric-card">
    <div class="kpi-metric-icon" style="background:#fef2f2;color:#dc2626">
      <i class="fas fa-scissors"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">This Month's Scrap Loss</div>
      <div class="kpi-metric-val" style="color:#dc2626"><?= number_format((float)$monthStats['month_wasted_meters'], 2) ?> m</div>
      <small class="text-muted"><?= (int)$monthStats['log_count'] ?> batch cutting loss incident(s)</small>
    </div>
  </div>

  <div class="kpi-metric-card">
    <div class="kpi-metric-icon" style="background:#fffbeb;color:#d97706">
      <i class="fas fa-chart-pie"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">Top Wastage Factor</div>
      <div class="kpi-metric-val" style="font-size:1.15rem;color:#b45309">
        <?= e($topReason['reason'] ?? 'None Reported') ?>
      </div>
      <small class="text-muted">
        <?php if (!empty($topReason)): ?>
          <?= number_format((float)$topReason['total_qty'], 1) ?> meters lost to this factor
        <?php else: ?>
          Zero cutting loss reported
        <?php endif; ?>
      </small>
    </div>
  </div>

  <div class="kpi-metric-card">
    <div class="kpi-metric-icon" style="background:#ecfdf5;color:#059669">
      <i class="fas fa-undo-alt"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">Leftover Cloth Salvaged</div>
      <div class="kpi-metric-val" style="color:#059669"><?= number_format((float)$allTimeStats['total_returned_meters'], 2) ?> m</div>
      <small class="text-muted">Residual meters returned to live inventory</small>
    </div>
  </div>
</div>

<!-- Filters Bar -->
<div class="card p-3 mb-3">
  <form method="GET" class="d-flex justify-between align-center flex-wrap gap-2">
    <div class="d-flex align-center flex-wrap gap-2">
      <input type="text" name="q" class="form-control" placeholder="Search batch, client or cloth..." value="<?= e($search) ?>" style="min-width:240px">
      
      <select name="reason" class="form-select" onchange="this.form.submit()">
        <option value="">All Loss Reasons</option>
        <option value="Stitching" <?= $reasonFilter === 'Stitching' ? 'selected' : '' ?>>🧵 Stitching Damage / Machine Jam</option>
        <option value="Cutting" <?= $reasonFilter === 'Cutting' ? 'selected' : '' ?>>✂️ Cutting Table Miscut</option>
        <option value="Mill" <?= $reasonFilter === 'Mill' ? 'selected' : '' ?>>⚠️ Mill Fabric Flaw / Stain</option>
        <option value="Sample" <?= $reasonFilter === 'Sample' ? 'selected' : '' ?>>👕 Sample / Alteration Loss</option>
        <option value="Remnant" <?= $reasonFilter === 'Remnant' ? 'selected' : '' ?>>✂️ End-of-Roll Bit</option>
      </select>

      <?php if (!empty($tailors)): ?>
      <select name="tailor" class="form-select" onchange="this.form.submit()">
        <option value="">All Tailors / Masters</option>
        <?php foreach ($tailors as $t): ?>
          <option value="<?= e($t['tailor_name']) ?>" <?= $tailorFilter === $t['tailor_name'] ? 'selected' : '' ?>>
            <?= e($t['tailor_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>

      <button type="submit" class="btn btn-outline-primary"><i class="fas fa-filter mr-1"></i> Filter</button>
      <?php if ($search || $reasonFilter || $tailorFilter): ?>
        <a href="<?= APP_URL ?>/admin/fashion-kingdom/wastage.php" class="btn btn-light"><i class="fas fa-times mr-1"></i> Clear</a>
      <?php endif; ?>
    </div>

    <div class="text-muted text-sm">
      Showing <strong><?= count($logs) ?></strong> record(s)
    </div>
  </form>
</div>

<!-- Wastage Logs Table -->
<div class="card" style="border:1px solid #e2e8f0;border-radius:12px;overflow:hidden">
  <div class="table-wrapper" style="overflow-x:auto">
    <table class="fk-table" style="width:100%;font-size:0.88rem">
      <thead>
        <tr style="background:#f8fafc;color:#334155;border-bottom:1px solid #e2e8f0">
          <th style="width:110px">Date</th>
          <th style="width:130px">Batch / Run</th>
          <th style="min-width:180px">Client &amp; Garment</th>
          <th style="width:120px" class="text-center">Expected vs Actual</th>
          <th style="width:130px" class="text-center">Wasted Qty</th>
          <th style="width:130px" class="text-center">Disposition</th>
          <th style="min-width:200px">Loss Reason &amp; Notes</th>
          <th style="width:130px">Master Tailor</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($logs)): ?>
        <tr>
          <td colspan="8" class="text-center text-muted py-5">
            <i class="fas fa-check-circle text-success" style="font-size:2.4rem;display:block;margin-bottom:12px;opacity:0.6"></i>
            <h5 style="color:#0f172a;font-weight:600;margin-bottom:4px">No Cutting Losses or Wastage Logged</h5>
            <p class="text-muted text-sm mb-0">Whenever production yield has leftover cloth or stitching damage, it will appear in this ledger.</p>
          </td>
        </tr>
        <?php else: ?>
          <?php foreach ($logs as $row): 
            $reasonClass = 'other';
            $rLow = strtolower($row['reason']);
            if (strpos($rLow, 'stitching') !== false || strpos($rLow, 'seam') !== false || strpos($rLow, 'machine') !== false) {
                $reasonClass = 'stitching';
            } elseif (strpos($rLow, 'cut') !== false || strpos($rLow, 'pattern') !== false) {
                $reasonClass = 'cutting';
            } elseif (strpos($rLow, 'flaw') !== false || strpos($rLow, 'mill') !== false || strpos($rLow, 'stain') !== false) {
                $reasonClass = 'mill';
            } elseif (strpos($rLow, 'sample') !== false || strpos($rLow, 'alteration') !== false) {
                $reasonClass = 'sample';
            }
          ?>
          <tr>
            <td>
              <div style="font-weight:600;color:#0f172a"><?= date('d M Y', strtotime($row['production_date'])) ?></div>
              <small class="text-muted"><?= date('H:i', strtotime($row['created_at'])) ?></small>
            </td>
            <td>
              <span class="badge" style="background:#eff6ff;color:#1e40af;font-family:monospace;font-weight:700">
                <?= e($row['consumption_no'] ?: ('PRD-' . $row['id'])) ?>
              </span>
            </td>
            <td>
              <div style="font-weight:600;color:#0f172a"><?= e($row['client_firm'] ?: 'In-house Batch') ?></div>
              <div style="font-size:0.78rem;color:#64748b"><?= e($row['garment_type']) ?></div>
            </td>
            <td class="text-center">
              <div style="font-size:0.85rem">
                <span style="color:#64748b"><?= (int)$row['theoretical_units'] ?> exp</span>
                <span class="mx-1">➔</span>
                <strong style="color:#0f172a"><?= (int)$row['units_produced'] ?> pcs</strong>
              </div>
              <?php if ($row['theoretical_units'] > $row['units_produced']): ?>
                <small class="text-danger" style="font-weight:700">-<?= (int)($row['theoretical_units'] - $row['units_produced']) ?> pcs loss</small>
              <?php endif; ?>
            </td>
            <td class="text-center">
              <?php if ($row['wasted_qty'] > 0): ?>
                <strong style="color:#dc2626;font-size:0.95rem">-<?= number_format((float)$row['wasted_qty'], 2) ?> <?= e($row['unit']) ?></strong>
              <?php else: ?>
                <span class="text-muted">0.00 <?= e($row['unit']) ?></span>
              <?php endif; ?>
              <?php if ($row['returned_qty'] > 0): ?>
                <div style="font-size:0.75rem;color:#059669">+<?= number_format((float)$row['returned_qty'], 2) ?> <?= e($row['unit']) ?> returned</div>
              <?php endif; ?>
            </td>
            <td class="text-center">
              <?php if ($row['disposition'] === 'scrapped'): ?>
                <span class="badge" style="background:#fef2f2;color:#b91c1c;border:1px solid #fecaca">
                  <i class="fas fa-trash-alt mr-1"></i> Scrapped
                </span>
              <?php elseif ($row['disposition'] === 'returned_to_stock'): ?>
                <span class="badge" style="background:#ecfdf5;color:#047857;border:1px solid #a7f3d0">
                  <i class="fas fa-undo-alt mr-1"></i> Stock Salvaged
                </span>
              <?php else: ?>
                <span class="badge" style="background:#fffbeb;color:#b45309;border:1px solid #fde68a">
                  <i class="fas fa-cut mr-1"></i> Split Salvage
                </span>
              <?php endif; ?>
            </td>
            <td>
              <span class="reason-badge <?= $reasonClass ?>">
                <?= e($row['reason']) ?>
              </span>
              <?php if (!empty($row['notes'])): ?>
                <div style="font-size:0.78rem;color:#475569;margin-top:4px">
                  <i class="fas fa-comment-alt text-muted mr-1"></i> <?= e($row['notes']) ?>
                </div>
              <?php endif; ?>
            </td>
            <td>
              <div style="font-weight:600;color:#334155"><?= e($row['tailor_name'] ?: 'Not Specified') ?></div>
              <small class="text-muted">By: <?= e($row['logged_by_name'] ?? 'Admin') ?></small>
            </td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
