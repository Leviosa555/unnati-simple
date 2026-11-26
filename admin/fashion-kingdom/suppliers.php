<?php
/**
 * Fashion Kingdom: Suppliers & Mills Directory
 * Single Purpose: Manage textile mills and trim supplier contact info.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$flashSuccess = '';
$flashError = '';

// Handle add / edit supplier
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    validateCSRF();
    $action = sanitize($_POST['action'] ?? 'add');
    $name   = sanitize(trim($_POST['name'] ?? ''));
    $person = sanitize(trim($_POST['contact_person'] ?? ''));
    $mobile = sanitize(trim($_POST['mobile'] ?? ''));
    $email  = sanitize(trim($_POST['email'] ?? ''));
    $gstin  = sanitize(trim($_POST['gstin'] ?? ''));
    $address= sanitize(trim($_POST['address'] ?? ''));

    if (empty($name)) {
        $flashError = 'Supplier name is required.';
    } else {
        try {
            if ($action === 'add') {
                db()->insert(
                    "INSERT INTO suppliers (name, contact_person, mobile, email, gstin, address, status)
                     VALUES (?, ?, ?, ?, ?, ?, 'active')",
                    [$name, $person, $mobile, $email, $gstin, $address]
                );
                $flashSuccess = 'Supplier added successfully!';
            } elseif ($action === 'edit') {
                $id = (int)($_POST['supplier_id'] ?? 0);
                db()->execute(
                    "UPDATE suppliers SET name = ?, contact_person = ?, mobile = ?, email = ?, gstin = ?, address = ? WHERE id = ?",
                    [$name, $person, $mobile, $email, $gstin, $address, $id]
                );
                $flashSuccess = 'Supplier updated successfully!';
            }
        } catch (Exception $e) {
            $flashError = 'Error saving supplier: ' . $e->getMessage();
        }
    }
}

// Fetch suppliers with order counts
$suppliers = db()->fetchAll("
    SELECT s.*, 
           COUNT(p.id) AS total_orders,
           COALESCE(SUM(p.total_amount), 0) AS total_spent
    FROM suppliers s
    LEFT JOIN purchases p ON s.id = p.supplier_id AND p.status = 'active'
    WHERE s.status = 'active'
    GROUP BY s.id
    ORDER BY s.name ASC
");

$pageTitle  = 'Suppliers & Mills Directory';
$activePage = 'fk_suppliers';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Suppliers']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<?php if ($flashSuccess): ?>
<div class="alert alert-success d-flex align-center gap-2 mb-3">
  <i class="fas fa-check-circle"></i> <?= e($flashSuccess) ?>
</div>
<?php endif; ?>
<?php if ($flashError): ?>
<div class="alert alert-danger d-flex align-center gap-2 mb-3">
  <i class="fas fa-exclamation-circle"></i> <?= e($flashError) ?>
</div>
<?php endif; ?>

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-truck text-primary mr-2"></i>Suppliers &amp; Mills Directory</h1>
    <p class="page-subtitle">Textile mills, cloth weavers &amp; button suppliers contact directory</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/bills.php" class="btn btn-outline-secondary"><i class="fas fa-file-invoice-dollar"></i> View Purchase Bills</a>
    <button type="button" class="btn btn-primary" onclick="openSupplierModal('add')">
      <i class="fas fa-plus"></i> Add New Supplier
    </button>
  </div>
</div>

<div class="card">
  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>Supplier / Mill Name</th>
          <th>Contact Person</th>
          <th>Phone / Mobile</th>
          <th>GSTIN</th>
          <th class="text-center">Orders</th>
          <th class="text-right">Total Purchase</th>
          <th class="text-center" style="width:90px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($suppliers)): ?>
        <tr>
          <td colspan="7" class="text-center text-muted py-5">
            <i class="fas fa-truck" style="font-size:2.5rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No suppliers registered yet</h5>
            <p class="text-sm">Click "Add New Supplier" to add your first textile mill or trim vendor.</p>
          </td>
        </tr>
        <?php else: ?>
        <?php foreach ($suppliers as $s): ?>
        <tr>
          <td>
            <strong style="color:#0f172a;font-size:0.92rem"><?= e($s['name']) ?></strong>
            <?php if (!empty($s['address'])): ?>
              <div class="text-xs text-muted"><?= e($s['address']) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e($s['contact_person'] ?: '—') ?></td>
          <td>
            <?php if (!empty($s['mobile'])): ?>
              <a href="tel:<?= e($s['mobile']) ?>" class="text-dark"><i class="fas fa-phone text-xs text-muted mr-1"></i><?= e($s['mobile']) ?></a>
            <?php else: ?>
              <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td><code><?= e($s['gstin'] ?: '—') ?></code></td>
          <td class="text-center">
            <span class="badge badge-light"><?= (int)$s['total_orders'] ?> bills</span>
          </td>
          <td class="text-right">
            <strong style="color:#059669"><?= formatCurrency($s['total_spent']) ?></strong>
          </td>
          <td class="text-center">
            <button type="button" class="btn-icon btn-sm btn-icon-light" 
                    onclick='editSupplier(<?= json_encode($s) ?>)' 
                    title="Edit Supplier">
              <i class="fas fa-edit"></i>
            </button>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add / Edit Supplier Modal -->
<div class="modal-overlay" id="supplierModal">
  <div class="modal modal-md">
    <div class="modal-header">
      <span class="modal-title" id="modalTitle"><i class="fas fa-truck text-primary mr-2"></i>Add Supplier</span>
      <button class="modal-close" onclick="closeModal('supplierModal')">&times;</button>
    </div>
    <form method="POST">
      <?= csrfField() ?>
      <input type="hidden" name="action" id="supplierAction" value="add">
      <input type="hidden" name="supplier_id" id="supplierId" value="0">
      <div class="modal-body p-4">
        <div class="form-group mb-3">
          <label class="form-label" style="font-weight:600">Supplier / Mill Name <span class="text-danger">*</span></label>
          <input type="text" name="name" id="suppName" class="form-control" required placeholder="e.g. Arvind Mills Ltd">
        </div>
        <div class="form-row mb-3" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Contact Person</label>
            <input type="text" name="contact_person" id="suppPerson" class="form-control" placeholder="e.g. Rajesh Kumar">
          </div>
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Mobile / Phone</label>
            <input type="text" name="mobile" id="suppMobile" class="form-control" placeholder="e.g. 9876543210">
          </div>
        </div>
        <div class="form-row mb-3" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">GSTIN</label>
            <input type="text" name="gstin" id="suppGstin" class="form-control" placeholder="27XXXXX0000X1Z5">
          </div>
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Email</label>
            <input type="email" name="email" id="suppEmail" class="form-control" placeholder="supplier@example.com">
          </div>
        </div>
        <div class="form-group mb-0">
          <label class="form-label" style="font-weight:600">Address / City</label>
          <input type="text" name="address" id="suppAddress" class="form-control" placeholder="e.g. Surat, Gujarat">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" onclick="closeModal('supplierModal')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i> Save Supplier</button>
      </div>
    </form>
  </div>
</div>

<script>
function openSupplierModal(mode) {
  document.getElementById('supplierAction').value = mode;
  document.getElementById('modalTitle').innerHTML = mode === 'add' ? '<i class="fas fa-truck text-primary mr-2"></i>Add Supplier' : '<i class="fas fa-edit text-primary mr-2"></i>Edit Supplier';
  if (mode === 'add') {
    document.getElementById('supplierId').value = 0;
    document.getElementById('suppName').value = '';
    document.getElementById('suppPerson').value = '';
    document.getElementById('suppMobile').value = '';
    document.getElementById('suppGstin').value = '';
    document.getElementById('suppEmail').value = '';
    document.getElementById('suppAddress').value = '';
  }
  document.getElementById('supplierModal').classList.add('open');
}

function editSupplier(s) {
  openSupplierModal('edit');
  document.getElementById('supplierId').value = s.id;
  document.getElementById('suppName').value = s.name || '';
  document.getElementById('suppPerson').value = s.contact_person || '';
  document.getElementById('suppMobile').value = s.mobile || '';
  document.getElementById('suppGstin').value = s.gstin || '';
  document.getElementById('suppEmail').value = s.email || '';
  document.getElementById('suppAddress').value = s.address || '';
}

function closeModal(id) {
  document.getElementById(id).classList.remove('open');
}
</script>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
