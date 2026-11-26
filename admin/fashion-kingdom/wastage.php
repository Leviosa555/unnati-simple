<?php
/**
 * Fashion Kingdom: Workshop Wastage & Cutting Scrap Ledger
 * Ultra-Clean Boutique View: 1 Row = 1 Batch Order Run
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

// Monthly Fabric Scrap
$monthFabric = (float)(db()->fetchOne("
    SELECT COALESCE(SUM(wasted_qty), 0) AS m 
    FROM material_wastage_logs 
    WHERE MONTH(production_date) = MONTH(NOW()) 
      AND YEAR(production_date) = YEAR(NOW()) 
      AND material_role = 'fabric' 
      AND disposition != 'returned_to_stock'
")['m'] ?? 0);

// Monthly Trims Scrap (Buttons, Canvas, Zips)
$monthTrims = (float)(db()->fetchOne("
    SELECT COALESCE(SUM(wasted_qty), 0) AS pcs 
    FROM material_wastage_logs 
    WHERE MONTH(production_date) = MONTH(NOW()) 
      AND YEAR(production_date) = YEAR(NOW()) 
      AND material_role != 'fabric' 
      AND disposition != 'returned_to_stock'
")['pcs'] ?? 0);

// Total Materials Returned / Salvaged to Stock
$totalReturned = (float)(db()->fetchOne("
    SELECT COALESCE(SUM(returned_qty), 0) AS total_ret 
    FROM material_wastage_logs 
    WHERE disposition != 'scrapped'
")['total_ret'] ?? 0);

// Fetch distinct tailors for dropdown filter
$tailors = db()->fetchAll("
    SELECT DISTINCT tailor_name 
    FROM material_wastage_logs 
    WHERE tailor_name IS NOT NULL AND tailor_name != '' 
    ORDER BY tailor_name ASC
");

// 1. Fetch Consolidated Batch Runs (1 Row = 1 Batch)
$runs = db()->fetchAll("
    SELECT 
        mwl.consumption_id,
        mwl.consumption_no,
        mwl.production_date,
        mwl.client_firm,
        mwl.garment_type,
        mwl.tailor_name,
        mwl.units_produced,
        mwl.theoretical_units,
        MAX(mwl.created_at) as latest_created_at,
        SUM(CASE WHEN mwl.disposition != 'returned_to_stock' THEN 1 ELSE 0 END) as scrap_count,
        SUM(CASE WHEN mwl.material_role = 'fabric' AND mwl.disposition != 'returned_to_stock' THEN mwl.wasted_qty ELSE 0 END) as run_fabric_wasted,
        SUM(CASE WHEN mwl.material_role = 'fabric' AND mwl.disposition != 'scrapped' THEN mwl.returned_qty ELSE 0 END) as run_fabric_returned
    FROM material_wastage_logs mwl
    WHERE $whereClause
    GROUP BY mwl.consumption_id, mwl.consumption_no, mwl.production_date, mwl.client_firm, mwl.garment_type, mwl.tailor_name, mwl.units_produced, mwl.theoretical_units
    ORDER BY mwl.production_date DESC, mwl.consumption_id DESC
", $params);

// 2. Fetch all itemized materials for these runs
$runIds = array_filter(array_column($runs, 'consumption_id'));
$itemsByRun = [];
if (!empty($runIds)) {
    $placeholders = implode(',', array_fill(0, count($runIds), '?'));
    $allItems = db()->fetchAll("
        SELECT mwl.*, u.full_name as logged_by_name 
        FROM material_wastage_logs mwl 
        LEFT JOIN users u ON mwl.created_by = u.id 
        WHERE mwl.consumption_id IN ($placeholders) 
        ORDER BY FIELD(mwl.material_role, 'fabric', 'button', 'other', 'zipper', 'hook'), mwl.id ASC
    ", $runIds);
    foreach ($allItems as $it) {
        $itemsByRun[$it['consumption_id']][] = $it;
    }
}

$pageTitle  = 'Workshop Wastage & Scrap Audit';
$activePage = 'fk_production';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Production', 'url' => APP_URL . '/admin/fashion-kingdom/production.php'],
    ['label' => 'Wastage & Scrap Ledger']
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
  letter-spacing: 0.5px;
  margin-bottom: 4px;
}
</style>

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-trash-alt text-danger mr-2"></i>Workshop Wastage &amp; Scrap Audit</h1>
    <p class="page-subtitle">Track cutting scrap, damaged trims &amp; salvaged stock per production run</p>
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
      <i class="fas fa-scroll"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">Month Fabric Scrap</div>
      <div class="kpi-metric-val" style="color:#dc2626"><?= number_format($monthFabric, 2) ?> m</div>
      <small class="text-muted">Cloth lost to stitching/cutting defects</small>
    </div>
  </div>

  <div class="kpi-metric-card">
    <div class="kpi-metric-icon" style="background:#fffbeb;color:#d97706">
      <i class="fas fa-circle"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">Month Trims Scrap</div>
      <div class="kpi-metric-val" style="color:#b45309"><?= number_format($monthTrims, 0) ?> pcs</div>
      <small class="text-muted">Buttons, canvas &amp; zips lost/damaged</small>
    </div>
  </div>

  <div class="kpi-metric-card">
    <div class="kpi-metric-icon" style="background:#ecfdf5;color:#059669">
      <i class="fas fa-boxes"></i>
    </div>
    <div>
      <div class="kpi-metric-lbl">Surplus Returned to Shelf</div>
      <div class="kpi-metric-val" style="color:#059669"><?= number_format($totalReturned, 1) ?> units</div>
      <small class="text-muted">Unused cloth &amp; trims preserved in stock</small>
    </div>
  </div>
</div>

<!-- Filter Bar -->
<div class="card mb-3" style="padding:16px 20px;border:1px solid #e2e8f0;border-radius:12px">
  <form method="GET" action="" class="d-flex justify-between align-center gap-2 flex-wrap">
    <div class="d-flex align-center gap-2 flex-wrap">
      <input type="text" name="q" class="form-control" placeholder="Search batch, client or material..." value="<?= e($search) ?>" style="min-width:260px">
      
      <select name="reason" class="form-select" onchange="this.form.submit()">
        <option value="">All Loss Reasons</option>
        <option value="Stitching" <?= $reasonFilter === 'Stitching' ? 'selected' : '' ?>>🧵 Stitching Damage / Machine Jam</option>
        <option value="Cutting" <?= $reasonFilter === 'Cutting' ? 'selected' : '' ?>>✂️ Cutting Table Miscut</option>
        <option value="Press" <?= $reasonFilter === 'Press' ? 'selected' : '' ?>>🔘 Button Press Shatter / Crack</option>
        <option value="Fusing" <?= $reasonFilter === 'Fusing' ? 'selected' : '' ?>>🔥 Heat Fusing Bubble / Scorch</option>
        <option value="Mill" <?= $reasonFilter === 'Mill' ? 'selected' : '' ?>>⚠️ Mill Defect / Stain</option>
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
      Showing <strong><?= count($runs) ?></strong> batch run(s)
    </div>
  </form>
</div>

<!-- Consolidated Batch Runs Table (Clean, Effortless Layout) -->
<div class="card" style="border:1px solid #e2e8f0;border-radius:12px;overflow:hidden">
  <div class="table-wrapper" style="overflow-x:auto">
    <table class="fk-table" style="width:100%;font-size:0.88rem">
      <thead>
        <tr style="background:#f8fafc;color:#334155;border-bottom:1px solid #e2e8f0">
          <th style="width:125px">Date &amp; Batch</th>
          <th style="min-width:180px">Client &amp; Garment</th>
          <th style="width:140px" class="text-center">Yield &amp; Tailor</th>
          <th style="min-width:320px">Materials Variance &amp; Loss Details</th>
          <th style="width:140px" class="text-center">Batch Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($runs)): ?>
        <tr>
          <td colspan="5" class="text-center text-muted py-5">
            <i class="fas fa-check-circle text-success" style="font-size:2.4rem;display:block;margin-bottom:12px;opacity:0.6"></i>
            <h5 style="color:#0f172a;font-weight:600;margin-bottom:4px">No Cutting Losses or Trims Scrap Logged</h5>
            <p class="text-muted text-sm mb-0">Whenever production yield has leftover cloth or damaged trims, it will appear here in a clean single row.</p>
          </td>
        </tr>
        <?php else: ?>
          <?php foreach ($runs as $r): 
            $cId = $r['consumption_id'];
            $items = $itemsByRun[$cId] ?? [];
            $hasScrap = ($r['scrap_count'] > 0);

            // Separate primary fabric from trims
            $fabricItem = null;
            $damagedTrims = [];
            $returnedTrimsCount = 0;

            foreach ($items as $it) {
                if ($it['material_role'] === 'fabric' && !$fabricItem) {
                    $fabricItem = $it;
                } else {
                    if ((float)$it['wasted_qty'] > 0) {
                        $damagedTrims[] = $it;
                    }
                    if ((float)$it['returned_qty'] > 0) {
                        $returnedTrimsCount += (float)$it['returned_qty'];
                    }
                }
            }
          ?>
          <tr>
            <!-- 1. Date & Batch No -->
            <td style="vertical-align:middle">
              <div style="font-weight:700;color:#0f172a"><?= date('d M Y', strtotime($r['production_date'])) ?></div>
              <span class="badge" style="background:#eff6ff;color:#1e40af;font-family:monospace;font-weight:700;margin-top:3px">
                <?= e($r['consumption_no'] ?: ('PRD-' . $cId)) ?>
              </span>
            </td>

            <!-- 2. Client & Garment -->
            <td style="vertical-align:middle">
              <div style="font-weight:700;color:#0f172a;font-size:0.92rem"><?= e($r['client_firm'] ?: 'In-house Order') ?></div>
              <div style="font-size:0.8rem;color:#64748b"><?= e($r['garment_type']) ?></div>
            </td>

            <!-- 3. Yield & Tailor -->
            <td class="text-center" style="vertical-align:middle">
              <div style="font-weight:800;color:#059669;font-size:0.95rem">
                <?= (int)$r['units_produced'] ?> pcs made
              </div>
              <small class="text-muted d-block">Expected ~<?= (int)$r['theoretical_units'] ?> pcs</small>
              <div style="font-size:0.78rem;color:#334155;margin-top:3px;font-weight:600">
                <i class="fas fa-user-tag text-xs text-muted"></i> <?= e($r['tailor_name'] ?: 'Master Ramesh') ?>
              </div>
            </td>

            <!-- 4. Ultra-Clean Materials Accounted For (No nested boxes) -->
            <td style="vertical-align:middle">
              <!-- Line 1: Primary Cloth Loss / Return (The Big Money Item) -->
              <?php if ($fabricItem): 
                $fabWasted = (float)$fabricItem['wasted_qty'];
                $fabReturned = (float)$fabricItem['returned_qty'];
              ?>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                  <?php if ($fabWasted > 0): ?>
                    <span style="color:#b91c1c;font-weight:800;font-size:0.88rem;background:#fef2f2;border:1px solid #fecaca;padding:2px 7px;border-radius:4px">
                      <i class="fas fa-trash-alt text-xs mr-1"></i> -<?= number_format($fabWasted, 2) ?>m cloth
                    </span>
                    <strong style="color:#0f172a"><?= e($fabricItem['material_name']) ?></strong>
                    <span style="font-size:0.78rem;color:#dc2626;font-weight:600">
                      (<?= e($fabricItem['reason']) ?>)
                    </span>
                  <?php elseif ($fabReturned > 0): ?>
                    <span style="color:#047857;font-weight:800;font-size:0.88rem;background:#ecfdf5;border:1px solid #a7f3d0;padding:2px 7px;border-radius:4px">
                      <i class="fas fa-undo text-xs mr-1"></i> +<?= number_format($fabReturned, 2) ?>m returned
                    </span>
                    <strong style="color:#0f172a"><?= e($fabricItem['material_name']) ?></strong>
                  <?php else: ?>
                    <span style="color:#047857;font-weight:600;font-size:0.84rem">
                      <i class="fas fa-check text-xs mr-1"></i> <?= e($fabricItem['material_name']) ?>: exact standard yield
                    </span>
                  <?php endif; ?>
                </div>
              <?php endif; ?>

              <!-- Line 2: Trims Summary (Compact, single-line text) -->
              <?php if (!empty($damagedTrims)): ?>
                <div style="margin-top:4px;font-size:0.78rem;display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                  <span style="color:#64748b;font-weight:600">Trims Damaged:</span>
                  <?php foreach ($damagedTrims as $dt): 
                    $dtWasted = (int)$dt['wasted_qty'];
                    $dtRole = strtolower($dt['material_role'] ?? 'trim');
                    if ($dtRole === 'other') $dtRole = 'canvas';
                  ?>
                    <span style="color:#b91c1c;font-weight:700;background:#fff1f2;padding:1px 5px;border-radius:3px">
                      <?= $dtWasted ?> <?= $dtRole ?><?= $dtWasted > 1 ? 's' : '' ?>
                    </span>
                  <?php endforeach; ?>
                  <span style="color:#94a3b8">·</span>
                  <span style="color:#059669;font-weight:600">
                    <i class="fas fa-check text-xs"></i> All surplus trims returned to drawer
                  </span>
                </div>
              <?php elseif ($returnedTrimsCount > 0): ?>
                <div style="margin-top:4px;font-size:0.76rem;color:#059669;font-weight:600">
                  <i class="fas fa-check-circle text-xs mr-1"></i> All surplus buttons &amp; canvas safely returned to store drawer
                </div>
              <?php endif; ?>
            </td>

            <!-- 5. Batch Status Badge -->
            <td class="text-center" style="vertical-align:middle">
              <?php if ($hasScrap): ?>
                <span class="badge" style="background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-weight:700;padding:5px 10px;font-size:0.76rem;display:inline-block">
                  <i class="fas fa-exclamation-triangle mr-1"></i> Scrap Logged
                </span>
                <?php if ($r['run_fabric_wasted'] > 0): ?>
                  <small class="d-block text-danger font-weight-bold mt-1" style="font-size:0.72rem">
                    -<?= number_format($r['run_fabric_wasted'], 2) ?>m cloth
                  </small>
                <?php endif; ?>
              <?php else: ?>
                <span class="badge" style="background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;font-weight:700;padding:5px 10px;font-size:0.76rem;display:inline-block">
                  <i class="fas fa-check-circle mr-1"></i> 100% Salvaged
                </span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
