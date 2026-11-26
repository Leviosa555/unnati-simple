<?php
/**
 * Fashion Kingdom: Supplier Bills & Invoices
 * Single Purpose: List and track wholesale inward invoices & purchase consignments.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$search = sanitize($_GET['search'] ?? '');
$page   = max(1, (int)($_GET['page'] ?? 1));

$where = ["p.status = 'active'"];
$params = [];

if ($search !== '') {
    $where[] = '(p.purchase_no LIKE ? OR p.supplier_invoice_no LIKE ? OR s.name LIKE ?)';
    $s = "%$search%";
    $params = [$s, $s, $s];
}

$w = implode(' AND ', $where);

// Total bills & metrics
$totalBills = (int)(db()->fetchOne("SELECT COUNT(*) AS c FROM purchases p LEFT JOIN suppliers s ON p.supplier_id=s.id WHERE $w", $params)['c'] ?? 0);
$totalSpend = (float)(db()->fetchOne("SELECT COALESCE(SUM(p.total_amount), 0) AS v FROM purchases p WHERE p.status='active'")['v'] ?? 0);

$pagination = paginate($totalBills, $page, 20);

// Fetch bills
$bills = db()->fetchAll("
    SELECT p.*, s.name AS supplier_name, s.mobile AS supplier_mobile,
           (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) AS item_count
    FROM purchases p
    LEFT JOIN suppliers s ON p.supplier_id = s.id
    WHERE $w
    ORDER BY p.purchase_date DESC, p.id DESC
    LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}
", $params);

$pageTitle  = 'Supplier Bills & Inward Invoices';
$activePage = 'fk_bills';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Supplier Bills']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-file-invoice-dollar text-primary mr-2"></i>Supplier Bills &amp; Invoices</h1>
    <p class="page-subtitle">Track wholesale delivery bills, invoice numbers &amp; spendings</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/suppliers.php" class="btn btn-outline-secondary"><i class="fas fa-truck"></i> Suppliers Directory</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_stock.php" class="btn btn-success"><i class="fas fa-plus"></i> New Inward Bill</a>
  </div>
</div>

<!-- Bills Summary -->
<div class="stats-grid mb-4" style="grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:14px">
  <div class="stat-card stat-card-primary">
    <div class="stat-icon"><i class="fas fa-file-invoice"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($totalBills) ?></div>
      <div class="stat-label">Inward Bills / Consignments</div>
    </div>
  </div>

  <div class="stat-card stat-card-success">
    <div class="stat-icon"><i class="fas fa-coins"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= formatCurrency($totalSpend) ?></div>
      <div class="stat-label">Total Spend on Raw Materials</div>
    </div>
  </div>
</div>

<div class="card">
  <!-- Search -->
  <form method="GET" class="table-filters p-3">
    <input type="text" name="search" class="form-control" placeholder="Search PO number, mill invoice, supplier name..." value="<?= e($search) ?>" style="max-width:340px">
    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Search</button>
    <?php if ($search): ?>
      <a href="?" class="btn btn-light btn-sm"><i class="fas fa-times"></i> Clear</a>
    <?php endif; ?>
  </form>

  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>PO / Purchase No</th>
          <th>Received Date</th>
          <th>Supplier / Mill</th>
          <th>Supplier Bill / Inv No</th>
          <th class="text-center">Items Inwarded</th>
          <th class="text-right">Total Amount</th>
          <th class="text-center" style="width:80px">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($bills)): ?>
        <tr>
          <td colspan="7" class="text-center text-muted py-5">
            <i class="fas fa-file-invoice" style="font-size:2.5rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No inward purchase bills recorded yet</h5>
            <p class="text-sm">Click "New Inward Bill" to record stock received from mills.</p>
          </td>
        </tr>
        <?php else: ?>
        <?php foreach ($bills as $b): ?>
        <tr>
          <td>
            <a href="<?= APP_URL ?>/admin/fashion-kingdom/bill_view.php?id=<?= $b['id'] ?>" class="text-primary" style="font-weight:700">
              <?= e($b['purchase_no']) ?>
            </a>
          </td>
          <td><?= date('d M Y', strtotime($b['purchase_date'])) ?></td>
          <td>
            <strong style="color:#0f172a"><?= e($b['supplier_name'] ?: 'Direct Mill Inward') ?></strong>
            <?php if (!empty($b['supplier_mobile'])): ?>
              <span class="text-xs text-muted d-block"><?= e($b['supplier_mobile']) ?></span>
            <?php endif; ?>
          </td>
          <td><code><?= e($b['supplier_invoice_no'] ?: '—') ?></code></td>
          <td class="text-center">
            <span class="badge badge-light"><?= (int)$b['item_count'] ?> item(s)</span>
          </td>
          <td class="text-right">
            <strong style="color:#059669;font-size:0.95rem"><?= formatCurrency($b['total_amount']) ?></strong>
          </td>
          <td class="text-center">
            <a href="<?= APP_URL ?>/admin/fashion-kingdom/bill_view.php?id=<?= $b['id'] ?>" class="btn btn-xs btn-outline-primary" title="View Bill Details">
              <i class="fas fa-eye"></i> View
            </a>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pagination['total_pages'] > 1): ?>
  <div class="card-footer d-flex justify-between align-center p-3">
    <span class="text-muted text-sm">Showing <?= count($bills) ?> of <?= number_format($totalBills) ?> bill(s)</span>
    <div class="pagination">
      <?php for ($p=1; $p<=$pagination['total_pages']; $p++): ?>
        <a href="?page=<?= $p ?>&search=<?= urlencode($search) ?>" class="page-link <?= $p == $page ? 'active' : '' ?>"><?= $p ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
