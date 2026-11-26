<?php
/**
 * Fashion Kingdom: Supply Orders & Uniform Billing
 * Single Purpose: Dedicated billing flow for institutional uniform supply orders.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$errors = [];
$successMsg = '';

// Handle creating supply invoice
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    validateCSRF();
    $clientName  = sanitize($_POST['client_name'] ?? '');
    $clientPhone = sanitize($_POST['client_phone'] ?? '');
    $clientGstin = sanitize($_POST['client_gstin'] ?? '');
    $poNumber    = sanitize($_POST['po_number'] ?? '');
    $saleDate    = sanitize($_POST['sale_date'] ?? date('Y-m-d'));
    $items       = $_POST['items'] ?? [];

    if (empty($clientName)) {
        $errors[] = 'Please enter client or institutional firm name.';
    }
    if (empty($items) || !is_array($items)) {
        $errors[] = 'Please add at least one uniform supply item.';
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            // 1. Get or create customer
            $customer = db()->fetchOne("SELECT id FROM customers WHERE name = ?", [$clientName]);
            if ($customer) {
                $customerId = (int)$customer['id'];
            } else {
                $customerId = db()->insert(
                    "INSERT INTO customers (name, mobile, gstin, customer_type, status) VALUES (?, ?, ?, 'wholesale', 'active')",
                    [$clientName, $clientPhone, $clientGstin]
                );
            }

            // 2. Generate invoice no
            $invoiceNo = 'SUP/' . date('Y/m') . '/' . str_pad((string)rand(1, 9999), 4, '0', STR_PAD_LEFT);
            $subtotal = 0;
            $taxAmount = 0;
            $grandTotal = 0;

            // Pre-calculate
            $validItems = [];
            foreach ($items as $item) {
                $desc  = sanitize($item['description'] ?? '');
                $qty   = (int)($item['qty'] ?? 0);
                $rate  = (float)($item['rate'] ?? 0);
                $gst   = (float)($item['gst_pct'] ?? 5.0);

                if (empty($desc) || $qty <= 0) continue;

                $lineSub = round($qty * $rate, 2);
                $lineGst = round($lineSub * ($gst / 100), 2);
                $lineTot = $lineSub + $lineGst;

                $subtotal += $lineSub;
                $taxAmount += $lineGst;
                $grandTotal += $lineTot;

                $validItems[] = [
                    'desc'     => $desc,
                    'qty'      => $qty,
                    'rate'     => $rate,
                    'gst_pct'  => $gst,
                    'gst_amt'  => $lineGst,
                    'line_tot' => $lineTot
                ];
            }

            if (empty($validItems)) {
                throw new Exception('Please provide valid uniform line items.');
            }

            // 3. Insert sale / invoice
            $saleId = db()->insert(
                "INSERT INTO sales (invoice_no, sale_date, customer_id, customer_name, customer_mobile, subtotal, tax_amount, grand_total, amount_received, payment_status, payment_method, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid', 'bank_transfer', 'active', ?, ?)",
                [$invoiceNo, $saleDate, $customerId, $clientName, $clientPhone, $subtotal, $taxAmount, $grandTotal, $grandTotal, "Institutional Supply Order PO: $poNumber", currentUserId()]
            );

            // 4. Insert line items
            foreach ($validItems as $vi) {
                db()->insert(
                    "INSERT INTO sale_items (sale_id, variant_id, sku_snapshot, product_name_snapshot, size_snapshot, qty, purchase_cost_snapshot, selling_price_snapshot, discount_amount, gst_pct_snapshot, gst_amount, line_total)
                     VALUES (?, NULL, 'UNIFORM', ?, 'Standard', ?, 0.00, ?, 0.00, ?, ?, ?)",
                    [$saleId, $vi['desc'], (int)$vi['qty'], $vi['rate'], $vi['gst_pct'], $vi['gst_amt'], $vi['line_tot']]
                );
            }

            db()->commit();
            header('Location: ' . APP_URL . '/admin/fashion-kingdom/billing.php?success=order_created');
            exit;

        } catch (Exception $e) {
            db()->rollBack();
            $errors[] = 'Failed to generate invoice: ' . $e->getMessage();
        }
    }
}

// Fetch recent supply invoices
$invoices = db()->fetchAll("
    SELECT s.*, c.gstin 
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    WHERE s.invoice_no LIKE 'SUP%' OR s.notes LIKE '%Institutional Supply%'
    ORDER BY s.sale_date DESC, s.id DESC
    LIMIT 20
");

$pageTitle  = 'Uniform Supply & Billing';
$activePage = 'fk_billing';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Supply Billing']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-file-invoice text-primary mr-2"></i>Uniform Supply Billing</h1>
    <p class="page-subtitle">Generate wholesale supply orders &amp; tax invoices for corporate clients</p>
  </div>
  <div class="d-flex align-center gap-2">
    <button type="button" class="btn btn-primary" onclick="document.getElementById('newSupplyOrderForm').scrollIntoView({behavior:'smooth'})">
      <i class="fas fa-plus"></i> Create Supply Invoice
    </button>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/index.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Home</a>
  </div>
</div>

<?php if (isset($_GET['success'])): ?>
<div class="alert alert-success d-flex align-center gap-2 mb-3">
  <i class="fas fa-check-circle"></i> Supply invoice created successfully!
</div>
<?php endif; ?>

<!-- 1. Recent Supply Orders Table -->
<div class="card mb-4">
  <div class="card-header p-3 bg-light" style="border-bottom:1px solid #e2e8f0">
    <strong style="color:#0f172a">Institutional Supply Invoices</strong>
  </div>
  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th>Invoice No</th>
          <th>Invoice Date</th>
          <th>Client Firm / Organization</th>
          <th>Phone / Mobile</th>
          <th class="text-right">Grand Total</th>
          <th class="text-center" style="width:90px">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($invoices)): ?>
        <tr>
          <td colspan="6" class="text-center text-muted py-5">
            <i class="fas fa-file-invoice" style="font-size:2.5rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No supply orders created yet</h5>
            <p class="text-sm">Use the form below to bill finished uniform batches to your clients.</p>
          </td>
        </tr>
        <?php else: ?>
        <?php foreach ($invoices as $inv): ?>
        <tr>
          <td><strong style="color:#2563eb"><?= e($inv['invoice_no']) ?></strong></td>
          <td><?= date('d M Y', strtotime($inv['sale_date'])) ?></td>
          <td>
            <strong style="color:#0f172a"><?= e($inv['customer_name']) ?></strong>
            <?php if (!empty($inv['notes'])): ?>
              <span class="text-xs text-muted d-block"><?= e($inv['notes']) ?></span>
            <?php endif; ?>
          </td>
          <td><?= e($inv['customer_mobile'] ?: '—') ?></td>
          <td class="text-right"><strong style="color:#059669;font-size:0.95rem"><?= formatCurrency($inv['grand_total']) ?></strong></td>
          <td class="text-center">
            <span class="badge badge-success"><?= strtoupper($inv['payment_status']) ?></span>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- 2. Create Supply Invoice Form -->
<form method="POST" id="newSupplyOrderForm">
  <?= csrfField() ?>
  <div class="card p-4">
    <h3 style="font-size:1.1rem;font-weight:700;color:#0f172a;margin-bottom:16px">
      <i class="fas fa-plus-circle text-primary mr-1"></i> New Supply Invoice
    </h3>

    <div class="form-row mb-3" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:16px">
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">Client / Institution Name <span class="text-danger">*</span></label>
        <input type="text" name="client_name" class="form-control" placeholder="e.g. G4S Security Agency" required>
      </div>
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">Client Phone / Contact</label>
        <input type="text" name="client_phone" class="form-control" placeholder="e.g. 9876543210">
      </div>
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">Client GSTIN</label>
        <input type="text" name="client_gstin" class="form-control" placeholder="Optional GSTIN">
      </div>
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">PO / Reference No</label>
        <input type="text" name="po_number" class="form-control" placeholder="e.g. PO-88912">
      </div>
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">Invoice Date <span class="text-danger">*</span></label>
        <input type="date" name="sale_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
      </div>
    </div>

    <!-- Line items -->
    <h4 style="font-size:0.95rem;font-weight:700;color:#0f172a;margin:20px 0 10px 0">Uniform Items to Bill:</h4>
    <div class="table-responsive-fk mb-3">
      <table class="data-table">
        <thead>
          <tr>
            <th style="min-width:240px">Uniform Description</th>
            <th style="width:120px">Qty (Pcs)</th>
            <th style="width:140px">Rate / Pc (₹)</th>
            <th style="width:100px">GST %</th>
            <th class="text-right" style="width:140px">Total (₹)</th>
            <th style="width:40px"></th>
          </tr>
        </thead>
        <tbody id="supplyItemsBody">
          <!-- Item rows inserted via JS -->
        </tbody>
      </table>
    </div>

    <button type="button" class="btn btn-sm btn-outline-primary mb-3" onclick="addSupplyItemRow()">
      <i class="fas fa-plus"></i> Add Another Uniform Item
    </button>

    <div class="d-flex justify-between align-center p-3 bg-light rounded flex-wrap gap-2">
      <span class="text-muted text-sm">Invoice Grand Total (incl. GST):</span>
      <span id="supplyGrandTotal" style="font-size:1.6rem;font-weight:800;color:#059669">₹0.00</span>
    </div>

    <div class="d-flex justify-end gap-2 mt-4 pt-3" style="border-top:1px solid #e2e8f0">
      <button type="submit" class="btn btn-touch btn-success">
        <i class="fas fa-check-circle mr-1"></i> Generate Supply Invoice
      </button>
    </div>
  </div>
</form>

<script>
function addSupplyItemRow(descVal = 'Security Guard Uniform Shirts (Size 38-42)', qtyVal = 50, rateVal = 650) {
  const tbody = document.getElementById('supplyItemsBody');
  const rowId = Date.now() + Math.random().toString(36).substring(2, 6);

  const tr = document.createElement('tr');
  tr.id = `sup_${rowId}`;
  tr.innerHTML = `
    <td>
      <input type="text" name="items[${rowId}][description]" class="form-control" value="${descVal}" required placeholder="e.g. Uniform Full Sleeve Shirt">
    </td>
    <td>
      <input type="number" min="1" name="items[${rowId}][qty]" class="form-control text-right sup-qty" value="${qtyVal}" required oninput="calcSupplyRow('${rowId}')">
    </td>
    <td>
      <input type="number" step="any" min="0" name="items[${rowId}][rate]" class="form-control text-right sup-rate" value="${rateVal}" required oninput="calcSupplyRow('${rowId}')">
    </td>
    <td>
      <select name="items[${rowId}][gst_pct]" class="form-select sup-gst" onchange="calcSupplyRow('${rowId}')">
        <option value="5" selected>5%</option>
        <option value="12">12%</option>
        <option value="18">18%</option>
      </select>
    </td>
    <td class="text-right">
      <strong class="sup-line-total" style="color:#0f172a">₹0.00</strong>
    </td>
    <td class="text-center">
      <button type="button" class="btn-icon btn-sm btn-icon-danger" onclick="this.closest('tr').remove(); calcSupplyGrandTotal()">&times;</button>
    </td>
  `;
  tbody.appendChild(tr);
  calcSupplyRow(rowId);
}

function calcSupplyRow(rowId) {
  const row = document.getElementById(`sup_${rowId}`);
  if (!row) return;

  const qty = parseFloat(row.querySelector('.sup-qty').value) || 0;
  const rate = parseFloat(row.querySelector('.sup-rate').value) || 0;
  const gst = parseFloat(row.querySelector('.sup-gst').value) || 0;

  const lineSub = qty * rate;
  const lineTot = lineSub * (1 + gst / 100);

  row.querySelector('.sup-line-total').textContent = '₹' + lineTot.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  calcSupplyGrandTotal();
}

function calcSupplyGrandTotal() {
  let total = 0;
  document.querySelectorAll('#supplyItemsBody tr').forEach(row => {
    const qty = parseFloat(row.querySelector('.sup-qty').value) || 0;
    const rate = parseFloat(row.querySelector('.sup-rate').value) || 0;
    const gst = parseFloat(row.querySelector('.sup-gst').value) || 0;
    total += (qty * rate) * (1 + gst / 100);
  });
  document.getElementById('supplyGrandTotal').textContent = '₹' + total.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

document.addEventListener('DOMContentLoaded', () => {
  addSupplyItemRow();
});
</script>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
