<?php
/**
 * Fashion Kingdom: View Single Purchase Bill
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$id = (int)($_GET['id'] ?? 0);
$bill = db()->fetchOne("
    SELECT p.*, s.name AS supplier_name, s.mobile AS supplier_mobile, s.gstin AS supplier_gstin, s.address AS supplier_address,
           u.full_name AS received_by_name
    FROM purchases p
    LEFT JOIN suppliers s ON p.supplier_id = s.id
    LEFT JOIN users u ON p.created_by = u.id
    WHERE p.id = ? AND p.status = 'active'
", [$id]);

if (!$bill) {
    header('Location: ' . APP_URL . '/admin/fashion-kingdom/bills.php');
    exit;
}

// Fetch items
$items = db()->fetchAll("
    SELECT pi.*, pv.sku, pv.size, p.name AS product_name, c.name AS category_name
    FROM purchase_items pi
    JOIN product_variants pv ON pi.variant_id = pv.id
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE pi.purchase_id = ?
", [$id]);

$pageTitle  = 'Bill #' . $bill['purchase_no'];
$activePage = 'fk_bills';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Supplier Bills', 'url' => APP_URL . '/admin/fashion-kingdom/bills.php'],
    ['label' => $bill['purchase_no']]
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-file-invoice text-primary mr-2"></i><?= e($bill['purchase_no']) ?></h1>
    <p class="page-subtitle">Supplier Inward Bill &bull; Received on <?= date('d M Y', strtotime($bill['purchase_date'])) ?></p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/bills.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> All Bills</a>
    <button onclick="window.print()" class="btn btn-outline-secondary"><i class="fas fa-print"></i> Print</button>
  </div>
</div>

<div class="card p-4 mb-4">
  <div class="d-flex justify-between flex-wrap gap-4 mb-4">
    <div>
      <span class="text-xs text-uppercase text-muted" style="letter-spacing:0.05em;font-weight:700">Supplier / Mill Details:</span>
      <h3 style="color:#0f172a;font-size:1.15rem;margin-top:4px"><?= e($bill['supplier_name'] ?: 'Direct Mill Inward') ?></h3>
      <?php if (!empty($bill['supplier_gstin'])): ?>
        <div class="text-sm text-muted">GSTIN: <code><?= e($bill['supplier_gstin']) ?></code></div>
      <?php endif; ?>
      <?php if (!empty($bill['supplier_mobile'])): ?>
        <div class="text-sm text-muted">Phone: <?= e($bill['supplier_mobile']) ?></div>
      <?php endif; ?>
      <?php if (!empty($bill['supplier_address'])): ?>
        <div class="text-sm text-muted"><?= e($bill['supplier_address']) ?></div>
      <?php endif; ?>
    </div>

    <div style="text-align:right">
      <div class="text-sm text-muted">Supplier Invoice No: <strong><?= e($bill['supplier_invoice_no'] ?: '—') ?></strong></div>
      <div class="text-sm text-muted">Date: <strong><?= date('d/m/Y', strtotime($bill['purchase_date'])) ?></strong></div>
      <div class="text-sm text-muted">Received By: <strong><?= e($bill['received_by_name'] ?: 'Admin') ?></strong></div>
      <div class="mt-2">
        <span class="text-xs text-muted d-block">Total Bill Amount:</span>
        <span style="font-size:1.5rem;font-weight:800;color:#059669"><?= formatCurrency($bill['total_amount']) ?></span>
      </div>
    </div>
  </div>

  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>#</th>
          <th>Material Name &amp; Description</th>
          <th>Specification</th>
          <th class="text-center">Quantity</th>
          <th class="text-right">Rate / Unit</th>
          <th class="text-right">GST %</th>
          <th class="text-right">GST Amount</th>
          <th class="text-right">Line Total</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($items as $idx => $it): ?>
        <tr>
          <td><?= $idx + 1 ?></td>
          <td>
            <strong style="color:#0f172a"><?= e($it['product_name']) ?></strong>
            <span class="text-xs text-muted d-block"><?= e($it['category_name']) ?></span>
          </td>
          <td><?= e($it['size'] ?: 'Standard') ?></td>
          <td class="text-center font-weight-bold"><?= number_format($it['qty']) ?></td>
          <td class="text-right"><?= formatCurrency($it['purchase_price']) ?></td>
          <td class="text-right"><?= (float)$it['purchase_gst_pct'] ?>%</td>
          <td class="text-right"><?= formatCurrency($it['purchase_gst_amount']) ?></td>
          <td class="text-right font-weight-bold" style="color:#0f172a"><?= formatCurrency($it['total_amount'] ?? $it['line_total'] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="background:#f8fafc;font-weight:700">
          <td colspan="7" class="text-right">Grand Total:</td>
          <td class="text-right" style="color:#059669;font-size:1.05rem"><?= formatCurrency($bill['total_amount']) ?></td>
        </tr>
      </tfoot>
    </table>
  </div>

  <?php if (!empty($bill['notes'])): ?>
  <div class="mt-4 p-3 bg-light rounded text-sm text-muted">
    <strong>Remarks / Notes:</strong> <?= e($bill['notes']) ?>
  </div>
  <?php endif; ?>
</div>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
