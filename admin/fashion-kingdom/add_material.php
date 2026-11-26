<?php
/**
 * Fashion Kingdom: Add New Material
 * First asks "What are you adding?" with big icon buttons, then displays a focused form tailored to that type.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

$errors = [];
$successMsg = '';

// Handle form submission
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    validateCSRF();
    $matType = sanitize($_POST['material_type'] ?? 'fabric');
    $name    = sanitize(trim($_POST['name'] ?? ''));
    $color   = sanitize(trim($_POST['color_spec'] ?? ''));
    $unit    = sanitize(trim($_POST['unit'] ?? 'Meters'));
    $price   = (float)($_POST['purchase_price'] ?? 0);
    $gstPct  = (float)($_POST['purchase_gst_pct'] ?? 5.0);
    $initialStock = (int)($_POST['initial_stock'] ?? 0);
    $minAlert = (int)($_POST['min_stock_alert'] ?? 10);

    if (empty($name)) {
        $errors[] = 'Please enter a material name.';
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            // Determine category
            $catId = 34; // default Fabrics
            if (in_array($matType, ['buttons', 'zipper', 'hook', 'canvas', 'other'])) {
                $catId = 35; // Trims & Accessories
            }

            // Generate clean SKU
            $cleanCode = strtoupper(preg_replace('/[^A-Z0-9]/', '', substr($name, 0, 6))) ?: 'MAT';
            $sku = 'MAT-' . $cleanCode . '-' . rand(10, 99);

            // Handle optional photo upload
            $imageFilename = null;
            if (!empty($_FILES['image']['name'])) {
                $uploaded = uploadImage($_FILES['image'], UPLOAD_PATH . 'products/', 'mat_');
                if ($uploaded) {
                    $imageFilename = $uploaded;
                }
            }

            // Size / specification string
            $specString = $color ? "$color ($unit)" : $unit;

            // 1. Insert product
            $productId = db()->insert(
                "INSERT INTO products (category_id, item_type, garment_category, name, brand, image, status, created_by)
                 VALUES (?, 'material', 'General', ?, ?, ?, 'active', ?)",
                [$catId, $name, ucfirst($matType), $imageFilename, currentUserId()]
            );

            // 2. Insert variant
            $gstAmount = round($price * ($gstPct / 100), 2);
            $priceWithGst = $price + $gstAmount;

            $variantId = db()->insert(
                "INSERT INTO product_variants (product_id, sku, size, purchase_price, purchase_gst_pct, purchase_gst_amount, purchase_price_with_gst, current_stock, min_stock_alert, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')",
                [$productId, $sku, $specString, $price, $gstPct, $gstAmount, $priceWithGst, $initialStock, $minAlert]
            );

            // 3. Log initial stock movement if > 0
            if ($initialStock > 0) {
                db()->insert(
                    "INSERT INTO stock_movements (variant_id, movement_type, qty_change, qty_before, qty_after, reference_id, reference_type, notes, created_by)
                     VALUES (?, 'adjustment', ?, 0, ?, ?, 'opening_stock', 'Initial Opening Stock Entry', ?)",
                    [$variantId, $initialStock, $initialStock, $variantId, currentUserId()]
                );
            }

            db()->commit();
            header('Location: ' . APP_URL . '/admin/fashion-kingdom/stock.php?success=material_created');
            exit;

        } catch (Exception $e) {
            db()->rollBack();
            $errors[] = 'Failed to create material: ' . $e->getMessage();
        }
    }
}

$pageTitle  = 'Add New Material';
$activePage = 'fk_add_material';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Stock', 'url' => APP_URL . '/admin/fashion-kingdom/stock.php'],
    ['label' => 'Add Material']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-tag text-primary mr-2"></i>Add New Material</h1>
    <p class="page-subtitle">Register a new fabric, button set, roll or trim for your store</p>
  </div>
  <div>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/stock.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Back to Stock</a>
  </div>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger mb-3">
  <ul class="mb-0 pl-3">
    <?php foreach ($errors as $err): ?>
      <li><?= e($err) ?></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<!-- Question 1: What are you adding? (Big Icon Selector) -->
<div class="card p-4 mb-4">
  <h3 style="font-size:1.05rem;font-weight:700;color:#0f172a;margin-bottom:14px">What are you adding?</h3>
  
  <div class="fk-type-grid">
    <div class="fk-type-card active" data-type="fabric" onclick="selectMaterialType('fabric')">
      <i class="fas fa-scroll" style="color:#3b82f6"></i>
      <span>Fabric / Cloth</span>
    </div>

    <div class="fk-type-card" data-type="buttons" onclick="selectMaterialType('buttons')">
      <i class="fas fa-dot-circle" style="color:#f59e0b"></i>
      <span>Buttons</span>
    </div>

    <div class="fk-type-card" data-type="canvas" onclick="selectMaterialType('canvas')">
      <i class="fas fa-layer-group" style="color:#8b5cf6"></i>
      <span>Canvas / Lining</span>
    </div>

    <div class="fk-type-card" data-type="zipper" onclick="selectMaterialType('zipper')">
      <i class="fas fa-sliders-h" style="color:#06b6d4"></i>
      <span>Zipper</span>
    </div>

    <div class="fk-type-card" data-type="hook" onclick="selectMaterialType('hook')">
      <i class="fas fa-link" style="color:#ec4899"></i>
      <span>Pant Hook &amp; Eye</span>
    </div>

    <div class="fk-type-card" data-type="other" onclick="selectMaterialType('other')">
      <i class="fas fa-tags" style="color:#64748b"></i>
      <span>Other Trims</span>
    </div>
  </div>
</div>

<!-- Focused Form for Selected Type -->
<form method="POST" enctype="multipart/form-data" id="addMaterialForm">
  <?= csrfField() ?>
  <input type="hidden" name="material_type" id="hiddenMaterialType" value="fabric">

  <div class="card p-4 mb-4">
    <h3 id="formSectionTitle" style="font-size:1.05rem;font-weight:700;color:#0f172a;margin-bottom:18px">
      Fabric / Cloth Details
    </h3>

    <div class="form-row mb-3" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:16px">
      <!-- Material Name -->
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600" id="nameLabel">Fabric Name <span class="text-danger">*</span></label>
        <input type="text" name="name" id="nameInput" class="form-control" placeholder="e.g. Pure White Cotton Fabric" required>
      </div>

      <!-- Color / Spec -->
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600" id="specLabel">Color / Finish</label>
        <input type="text" name="color_spec" id="specInput" class="form-control" placeholder="e.g. Crisp White / 60s Count">
      </div>

      <!-- Unit of Measurement -->
      <div class="form-group mb-0">
        <label class="form-label" style="font-weight:600">Measurement Unit</label>
        <select name="unit" id="unitSelect" class="form-select">
          <option value="Meter" selected>Meters</option>
          <option value="Roll">Rolls</option>
          <option value="Pcs">Pieces</option>
          <option value="Packet">Packets</option>
          <option value="Set">Sets</option>
        </select>
      </div>
    </div>

    <div class="form-row mb-3" style="display:grid;grid-template-columns:1fr;gap:16px">
      <!-- Cost Price -->
      <div class="form-group mb-0" style="max-width:320px">
        <label class="form-label" style="font-weight:600">Rate / Unit (₹) <span class="text-danger">*</span></label>
        <input type="number" step="any" min="0" name="purchase_price" class="form-control" placeholder="0.00" required>
      </div>
    </div>

    <!-- Collapsible Advanced Options -->
    <details class="fk-more-options mb-3" style="border:1px dashed #cbd5e1;border-radius:8px;padding:12px 14px;background:#f8fafc">
      <summary style="font-weight:600;font-size:0.86rem;color:#475569;cursor:pointer">
        <i class="fas fa-sliders-h text-muted mr-1"></i> More options (GST %, Opening Stock, Low Stock Alert)
      </summary>
      <div class="form-row mt-3" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:14px">
        <!-- GST % -->
        <div class="form-group mb-0">
          <label class="form-label text-xs" style="font-weight:600">GST %</label>
          <select name="purchase_gst_pct" class="form-select form-select-sm">
            <option value="0">0% (Nil)</option>
            <option value="5" selected>5% (Fabric standard)</option>
            <option value="12">12% (Trims standard)</option>
            <option value="18">18%</option>
          </select>
        </div>

        <!-- Opening Stock -->
        <div class="form-group mb-0">
          <label class="form-label text-xs" style="font-weight:600">Opening Stock in Hand</label>
          <input type="number" min="0" name="initial_stock" class="form-control form-control-sm" value="0">
        </div>

        <!-- Low Stock Alert -->
        <div class="form-group mb-0">
          <label class="form-label text-xs" style="font-weight:600">Low Stock Alert Level</label>
          <input type="number" min="1" name="min_stock_alert" class="form-control form-control-sm" value="10">
        </div>
      </div>
    </details>

    <!-- Optional Photo -->
    <div class="form-group mb-0 mt-3 pt-3" style="border-top:1px solid #e2e8f0">
      <label class="form-label" style="font-weight:600"><i class="fas fa-camera mr-1"></i> Sample / Swatch Photo (Optional)</label>
      <input type="file" name="image" class="form-control" accept="image/*" style="max-width:380px">
    </div>

    <div class="d-flex justify-end gap-2 mt-4 pt-3" style="border-top:1px solid #e2e8f0">
      <a href="<?= APP_URL ?>/admin/fashion-kingdom/stock.php" class="btn btn-light">Cancel</a>
      <button type="submit" class="btn btn-touch btn-primary">
        <i class="fas fa-save mr-1"></i> Save Material
      </button>
    </div>
  </div>
</form>

<script>
const TYPE_CONFIGS = {
  fabric: {
    title: 'Fabric / Cloth Details',
    nameLabel: 'Fabric Name',
    namePlaceholder: 'e.g. Navy Blue Poly-Viscose Suiting',
    specLabel: 'Color / Weave',
    specPlaceholder: 'e.g. Navy Blue / 60-inch width',
    unit: 'Meter'
  },
  buttons: {
    title: 'Button Details',
    nameLabel: 'Button Name',
    namePlaceholder: 'e.g. 18L Pearl White Shirt Placket Buttons',
    specLabel: 'Size / Line (L)',
    specPlaceholder: 'e.g. 18L (11.5mm) / 4-Hole',
    unit: 'Pcs'
  },
  canvas: {
    title: 'Canvas & Interlining Details',
    nameLabel: 'Canvas Name',
    namePlaceholder: 'e.g. Shirt Collar Fusing Canvas',
    specLabel: 'Roll Width / Type',
    specPlaceholder: 'e.g. Hard Fusing / 30 Meter Roll',
    unit: 'Roll'
  },
  zipper: {
    title: 'Zipper Details',
    nameLabel: 'Zipper Name',
    namePlaceholder: 'e.g. 7-inch Brass Pant Zipper',
    specLabel: 'Teeth Type & Length',
    specPlaceholder: 'e.g. Brass Metal #4 / Navy Blue tape',
    unit: 'Pcs'
  },
  hook: {
    title: 'Pant Hook & Eye Details',
    nameLabel: 'Hook Name',
    namePlaceholder: 'e.g. Stainless Steel 2-Part Trouser Hook',
    specLabel: 'Packaging Spec',
    specPlaceholder: 'e.g. 100 sets / packet',
    unit: 'Set'
  },
  other: {
    title: 'Trim / Thread / Accessory Details',
    nameLabel: 'Item Name',
    namePlaceholder: 'e.g. Black Poly Sewing Thread Spool',
    specLabel: 'Color / Code',
    specPlaceholder: 'e.g. Black #000 / 1000m',
    unit: 'Pcs'
  }
};

function selectMaterialType(type) {
  document.querySelectorAll('.fk-type-card').forEach(c => c.classList.remove('active'));
  const activeCard = document.querySelector(`.fk-type-card[data-type="${type}"]`);
  if (activeCard) activeCard.classList.add('active');

  document.getElementById('hiddenMaterialType').value = type;
  const cfg = TYPE_CONFIGS[type] || TYPE_CONFIGS.fabric;

  document.getElementById('formSectionTitle').textContent = cfg.title;
  document.getElementById('nameLabel').innerHTML = `${cfg.nameLabel} <span class="text-danger">*</span>`;
  document.getElementById('nameInput').placeholder = cfg.namePlaceholder;
  document.getElementById('specLabel').textContent = cfg.specLabel;
  document.getElementById('specInput').placeholder = cfg.specPlaceholder;
  document.getElementById('unitSelect').value = cfg.unit;
}
</script>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
