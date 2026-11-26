<?php
/**
 * Fashion Kingdom: Stock History
 * Single Purpose: Clean, readable audit trail of stock received, cutting usage, and adjustments.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$variantId = (int)($_GET['variant_id'] ?? 0);
$type      = sanitize($_GET['type'] ?? 'all');
$page      = max(1, (int)($_GET['page'] ?? 1));

$where = ["p.item_type = 'material'"];
$params = [];

if ($variantId > 0) {
    $where[] = 'sm.variant_id = ?';
    $params[] = $variantId;
}

if ($type === 'inward') {
    $where[] = "sm.movement_type = 'purchase'";
} elseif ($type === 'cutting') {
    $where[] = "(sm.movement_type = 'adjustment' AND sm.reference_type = 'production_consumption')";
} elseif ($type === 'adjustment') {
    $where[] = "(sm.movement_type = 'adjustment' AND sm.reference_type != 'production_consumption')";
}

$w = implode(' AND ', $where);

// Total movements
$totalMovements = (int)(db()->fetchOne("
    SELECT COUNT(*) AS c 
    FROM stock_movements sm 
    JOIN product_variants pv ON sm.variant_id = pv.id 
    JOIN products p ON pv.product_id = p.id 
    WHERE $w
", $params)['c'] ?? 0);

$pagination = paginate($totalMovements, $page, 25);

// Fetch movements
$movements = db()->fetchAll("
    SELECT sm.*, pv.sku, pv.size, p.name AS product_name, u.full_name AS user_name
    FROM stock_movements sm
    JOIN product_variants pv ON sm.variant_id = pv.id
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN users u ON sm.created_by = u.id
    WHERE $w
    ORDER BY sm.created_at DESC, sm.id DESC
    LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}
", $params);

$pageTitle  = 'Stock History';
$activePage = 'fk_history';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Stock History']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-history text-primary mr-2"></i>Stock History</h1>
    <p class="page-subtitle">Audit trail of material inward receipts, tailor cutting logs &amp; adjustments</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/stock.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Current Stock</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_stock.php" class="btn btn-success"><i class="fas fa-plus"></i> Receive Stock</a>
  </div>
</div>

<div class="card">
  <!-- Filter tabs -->
  <div class="d-flex gap-2 p-3 bg-light" style="border-bottom:1px solid #e2e8f0;flex-wrap:wrap">
    <a href="?type=all<?= $variantId ? '&variant_id=' . $variantId : '' ?>" class="btn btn-sm <?= $type === 'all' ? 'btn-primary' : 'btn-light' ?>">All Activity</a>
    <a href="?type=inward<?= $variantId ? '&variant_id=' . $variantId : '' ?>" class="btn btn-sm <?= $type === 'inward' ? 'btn-success' : 'btn-light' ?>"><i class="fas fa-arrow-down"></i> Stock Received</a>
    <a href="?type=cutting<?= $variantId ? '&variant_id=' . $variantId : '' ?>" class="btn btn-sm <?= $type === 'cutting' ? 'btn-danger' : 'btn-light' ?>"><i class="fas fa-cut"></i> Cutting Consumed</a>
    <a href="?type=adjustment<?= $variantId ? '&variant_id=' . $variantId : '' ?>" class="btn btn-sm <?= $type === 'adjustment' ? 'btn-warning' : 'btn-light' ?>"><i class="fas fa-sliders-h"></i> Manual Adjustments</a>
  </div>

  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>Date &amp; Time</th>
          <th>Material</th>
          <th>Activity Type</th>
          <th class="text-center">Change</th>
          <th class="text-center">Before &rarr; After</th>
          <th>Reference / Notes</th>
          <th>Logged By</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($movements)): ?>
        <tr>
          <td colspan="7" class="text-center text-muted py-5">
            <i class="fas fa-history" style="font-size:2.5rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No stock movements recorded yet</h5>
            <p class="text-sm">Activity will appear here when you receive stock or record production cuts.</p>
          </td>
        </tr>
        <?php else: ?>
        <?php foreach ($movements as $m):
          $isPositive = $m['qty_change'] > 0;
          $isCutting = ($m['reference_type'] === 'production_consumption');
        ?>
        <tr>
          <td class="text-nowrap text-sm text-muted">
            <?= date('d M Y, h:i A', strtotime($m['created_at'])) ?>
          </td>
          <td>
            <strong style="color:#0f172a"><?= e($m['product_name']) ?></strong>
            <span class="text-xs text-muted d-block"><?= e($m['size'] ?: 'Standard') ?></span>
          </td>
          <td>
            <?php if ($m['movement_type'] === 'purchase'): ?>
              <span class="badge badge-success"><i class="fas fa-plus"></i> Stock Received</span>
            <?php elseif ($isCutting): ?>
              <span class="badge badge-danger"><i class="fas fa-cut"></i> Cutting Used</span>
            <?php else: ?>
              <span class="badge badge-warning"><i class="fas fa-sliders-h"></i> Adjustment</span>
            <?php endif; ?>
          </td>
          <td class="text-center">
            <strong style="color:<?= $isPositive ? '#059669' : '#dc2626' ?>;font-size:0.95rem">
              <?= $isPositive ? '+' . number_format($m['qty_change']) : number_format($m['qty_change']) ?>
            </strong>
          </td>
          <td class="text-center text-sm">
            <span class="text-muted"><?= number_format($m['qty_before']) ?></span> &rarr; <strong><?= number_format($m['qty_after']) ?></strong>
          </td>
          <td>
            <span class="text-sm"><?= e($m['notes'] ?: '—') ?></span>
          </td>
          <td class="text-sm text-muted">
            <?= e($m['user_name'] ?: 'Admin') ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pagination['total_pages'] > 1): ?>
  <div class="card-footer d-flex justify-between align-center p-3">
    <span class="text-muted text-sm">Showing <?= count($movements) ?> of <?= number_format($totalMovements) ?> entries</span>
    <div class="pagination">
      <?php for ($p=1; $p<=$pagination['total_pages']; $p++): ?>
        <a href="?page=<?= $p ?>&type=<?= e($type) ?><?= $variantId ? '&variant_id=' . $variantId : '' ?>" class="page-link <?= $p == $page ? 'active' : '' ?>"><?= $p ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
