<?php
/**
 * Fashion Kingdom: Stock List
 * Single Purpose: Clean, readable inventory view for boutique staff.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

// Handle photo upload if submitted
$flashSuccess = '';
$flashError = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_photo') {
    validateCSRF();
    $productId = (int)($_POST['product_id'] ?? 0);
    if ($productId > 0 && !empty($_FILES['material_photo']['name'])) {
        $uploaded = uploadImage($_FILES['material_photo'], UPLOAD_PATH . 'products/', 'mat_');
        if ($uploaded) {
            db()->execute("UPDATE products SET image = ? WHERE id = ?", [$uploaded, $productId]);
            $flashSuccess = 'Material photo updated successfully!';
        } else {
            $flashError = 'Failed to upload photo. Please ensure it is a valid image (JPG, PNG, WEBP) under 5MB.';
        }
    }
}

// Filters & Pagination
$search = sanitize($_GET['search'] ?? '');
$filter = sanitize($_GET['filter'] ?? 'all'); // all, low_stock, out_of_stock, fabrics, buttons, trims
$page   = max(1, (int)($_GET['page'] ?? 1));

$where = ["pv.status = 'active'", "p.status = 'active'", "p.item_type = 'material'"];
$params = [];

if ($search !== '') {
    $where[] = '(p.name LIKE ? OR p.brand LIKE ? OR pv.size LIKE ?)';
    $s = "%$search%";
    $params = array_merge($params, [$s, $s, $s]);
}

if ($filter === 'low_stock') {
    $where[] = 'pv.current_stock > 0 AND pv.current_stock <= pv.min_stock_alert';
} elseif ($filter === 'out_of_stock') {
    $where[] = 'pv.current_stock = 0';
} elseif ($filter === 'fabrics') {
    $where[] = "(p.name LIKE '%Fabric%' OR p.name LIKE '%Cloth%' OR pv.size LIKE '%Meter%' OR pv.size LIKE '%Color%')";
} elseif ($filter === 'buttons') {
    $where[] = "(p.name LIKE '%Button%' OR pv.sku LIKE '%BTN%' OR p.brand LIKE '%Button%')";
} elseif ($filter === 'trims') {
    $where[] = "(p.name LIKE '%Zip%' OR p.name LIKE '%Hook%' OR p.name LIKE '%Canvas%' OR p.name LIKE '%Thread%')";
}

$w = implode(' AND ', $where);

// Counts & Top 4 KPIs
$totalItems = (int)(db()->fetchOne("SELECT COUNT(*) AS c FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE pv.status='active' AND p.status='active' AND p.item_type='material'")['c'] ?? 0);
$lowCount   = (int)(db()->fetchOne("SELECT COUNT(*) AS c FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE pv.status='active' AND p.status='active' AND p.item_type='material' AND pv.current_stock > 0 AND pv.current_stock <= pv.min_stock_alert")['c'] ?? 0);
$outCount   = (int)(db()->fetchOne("SELECT COUNT(*) AS c FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE pv.status='active' AND p.status='active' AND p.item_type='material' AND pv.current_stock = 0")['c'] ?? 0);
$totalVal   = (float)(db()->fetchOne("SELECT COALESCE(SUM(pv.purchase_price_with_gst * pv.current_stock), 0) AS v FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE pv.status='active' AND p.status='active' AND p.item_type='material'")['v'] ?? 0);

// Total matching rows
$totalMatching = (int)(db()->fetchOne("SELECT COUNT(*) AS c FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE $w", $params)['c'] ?? 0);
$pagination = paginate($totalMatching, $page, 30);

// Fetch items
$materials = db()->fetchAll("
    SELECT pv.id AS variant_id, pv.sku, pv.size, pv.current_stock, pv.min_stock_alert,
           pv.purchase_price_with_gst, pv.purchase_price,
           p.id AS product_id, p.name AS product_name, p.brand, p.image,
           COALESCE(c.name, 'General') AS category_name
    FROM product_variants pv
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE $w
    ORDER BY (pv.current_stock <= pv.min_stock_alert) DESC, p.name ASC
    LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}
", $params);

// Process materials formatting
foreach ($materials as &$m) {
    $rawSize = trim($m['size'] ?? '');
    $isFabric = (stripos($m['product_name'], 'Fabric') !== false || stripos($m['product_name'], 'Cloth') !== false || stripos($rawSize, 'Meter') !== false);
    $isButton = (stripos($m['product_name'], 'Button') !== false || stripos($m['sku'], 'BTN') !== false);

    $unit = 'Units';
    if ($isFabric) $unit = 'Meters';
    elseif ($isButton) $unit = 'Pieces';
    elseif (stripos($rawSize, 'Roll') !== false) $unit = 'Rolls';
    elseif (stripos($rawSize, 'Pcs') !== false) $unit = 'Pieces';
    elseif (stripos($rawSize, 'Set') !== false) $unit = 'Sets';
    elseif (!empty($rawSize) && stripos($rawSize, 'Color:') === false) $unit = $rawSize;

    $m['unit_label'] = $unit;
    $m['is_fabric']  = $isFabric;
    $m['is_button']  = $isButton;
    $m['val']        = (float)$m['current_stock'] * (float)$m['purchase_price_with_gst'];
}
unset($m);

$pageTitle  = 'Material Stock & Inventory';
$activePage = 'fk_stock';
$breadcrumb = [['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'], ['label' => 'Material Stock']];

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

<!-- Header with Back & Primary Action -->
<div class="page-header d-flex justify-between align-center flex-wrap gap-2 mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-boxes text-primary mr-2"></i>Material Stock</h1>
    <p class="page-subtitle">Available cloth rolls, buttons, zippers, canvas &amp; trims</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/index.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Home</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_material.php" class="btn btn-outline-primary"><i class="fas fa-plus"></i> New Material</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_stock.php" class="btn btn-success"><i class="fas fa-truck-loading"></i> Receive Stock</a>
  </div>
</div>

<!-- 4 Clean First-Glance KPI Cards -->
<div class="stats-grid mb-4" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:14px">
  <div class="stat-card stat-card-primary">
    <div class="stat-icon"><i class="fas fa-boxes"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($totalItems) ?></div>
      <div class="stat-label">Total Material Items</div>
    </div>
  </div>

  <div class="stat-card stat-card-success">
    <div class="stat-icon"><i class="fas fa-rupee-sign"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= formatCurrency($totalVal) ?></div>
      <div class="stat-label">Total Stock Valuation</div>
    </div>
  </div>

  <a href="?filter=low_stock" class="stat-card stat-card-warning text-decoration-none">
    <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($lowCount) ?></div>
      <div class="stat-label">Low Stock (Reorder Soon)</div>
    </div>
  </a>

  <a href="?filter=out_of_stock" class="stat-card stat-card-danger text-decoration-none">
    <div class="stat-icon"><i class="fas fa-times-circle"></i></div>
    <div class="stat-body">
      <div class="stat-value"><?= number_format($outCount) ?></div>
      <div class="stat-label">Out of Stock (Zero)</div>
    </div>
  </a>
</div>

<div class="card">
  <!-- Clean Category Filter Pills -->
  <div style="padding:12px 18px;border-bottom:1px solid #e2e8f0;display:flex;gap:8px;background:#f8fafc;flex-wrap:wrap">
    <a href="?filter=all" class="btn btn-sm <?= $filter === 'all' ? 'btn-primary' : 'btn-light' ?>">All Items (<?= $totalItems ?>)</a>
    <a href="?filter=fabrics" class="btn btn-sm <?= $filter === 'fabrics' ? 'btn-primary' : 'btn-light' ?>"><i class="fas fa-scroll"></i> Fabrics</a>
    <a href="?filter=buttons" class="btn btn-sm <?= $filter === 'buttons' ? 'btn-primary' : 'btn-light' ?>"><i class="fas fa-dot-circle"></i> Buttons</a>
    <a href="?filter=trims" class="btn btn-sm <?= $filter === 'trims' ? 'btn-primary' : 'btn-light' ?>"><i class="fas fa-tags"></i> Trims &amp; Canvas</a>
    <a href="?filter=low_stock" class="btn btn-sm <?= $filter === 'low_stock' ? 'btn-warning' : 'btn-light' ?>"><i class="fas fa-exclamation-triangle"></i> Low Stock (<?= $lowCount ?>)</a>
    <a href="?filter=out_of_stock" class="btn btn-sm <?= $filter === 'out_of_stock' ? 'btn-danger' : 'btn-light' ?>"><i class="fas fa-times-circle"></i> Out of Stock (<?= $outCount ?>)</a>
  </div>

  <!-- Search Bar -->
  <form method="GET" class="table-filters" style="padding:14px 18px">
    <input type="hidden" name="filter" value="<?= e($filter) ?>">
    <input type="text" name="search" class="form-control" placeholder="Search material name, fabric color, spec..." value="<?= e($search) ?>" style="max-width:320px">
    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Search</button>
    <?php if ($search): ?>
      <a href="?filter=<?= e($filter) ?>" class="btn btn-light btn-sm"><i class="fas fa-times"></i> Clear</a>
    <?php endif; ?>
  </form>

  <!-- Stock Table -->
  <div class="table-responsive-fk">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:50px">Photo</th>
          <th>Material Name &amp; Type</th>
          <th>Specification / Color</th>
          <th class="text-center">Stock Level</th>
          <th class="text-right">Unit Rate</th>
          <th class="text-right">Stock Value</th>
          <th class="text-center" style="width:110px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($materials)): ?>
        <tr>
          <td colspan="7" class="text-center text-muted py-5">
            <i class="fas fa-boxes" style="font-size:2.4rem;opacity:0.3;display:block;margin-bottom:10px"></i>
            <h5>No materials found</h5>
            <p class="text-sm">Click "Receive Stock" to log inward items or "New Material" to register one.</p>
            <a href="<?= APP_URL ?>/admin/fashion-kingdom/add_stock.php" class="btn btn-sm btn-success mt-2">
              <i class="fas fa-plus"></i> Receive First Stock
            </a>
          </td>
        </tr>
        <?php else: ?>
        <?php foreach ($materials as $m):
          $isLow = ($m['current_stock'] > 0 && $m['current_stock'] <= $m['min_stock_alert']);
          $isOut = ($m['current_stock'] <= 0);
          $imgUrl = (!empty($m['image']) && file_exists(UPLOAD_PATH . 'products/' . $m['image'])) ? APP_URL . '/uploads/products/' . e($m['image']) : '';
        ?>
        <tr class="<?= $isOut ? 'bg-danger-subtle' : ($isLow ? 'bg-warning-subtle' : '') ?>">
          <!-- Photo Thumbnail -->
          <td class="text-center">
            <?php if ($imgUrl): ?>
              <img src="<?= $imgUrl ?>" alt="<?= e($m['product_name']) ?>" 
                   onclick="viewMaterialPhoto('<?= $imgUrl ?>', '<?= e(addslashes($m['product_name'])) ?>', '<?= e($m['size']) ?>')"
                   style="width:38px;height:38px;border-radius:6px;object-fit:cover;cursor:pointer;border:1px solid #cbd5e1">
            <?php else: ?>
              <div onclick="openUploadPhotoModal(<?= $m['product_id'] ?>, '<?= e(addslashes($m['product_name'])) ?>', '')" 
                   style="width:38px;height:38px;border-radius:6px;background:#f1f5f9;border:1px dashed #cbd5e1;display:flex;align-items:center;justify-content:center;color:#94a3b8;cursor:pointer" title="Add photo">
                <i class="fas <?= $m['is_fabric'] ? 'fa-scroll' : ($m['is_button'] ? 'fa-dot-circle' : 'fa-camera') ?>"></i>
              </div>
            <?php endif; ?>
          </td>

          <!-- Material Name & Category -->
          <td>
            <div style="font-weight:700;color:#0f172a;font-size:0.92rem"><?= e($m['product_name']) ?></div>
            <span class="badge badge-light text-xs" style="background:#f1f5f9;color:#475569"><?= e($m['category_name']) ?></span>
          </td>

          <!-- Specs / Size -->
          <td>
            <span class="text-sm text-muted"><?= e($m['size'] ?: 'Standard') ?></span>
          </td>

          <!-- Available Stock Pill -->
          <td class="text-center">
            <?php if ($isOut): ?>
              <span class="badge badge-danger" style="font-weight:700">0 <?= e($m['unit_label']) ?> • Out</span>
            <?php elseif ($isLow): ?>
              <span class="badge badge-warning" style="font-weight:700"><?= number_format($m['current_stock']) ?> <?= e($m['unit_label']) ?> • Low</span>
            <?php else: ?>
              <span class="badge badge-success" style="font-weight:700"><?= number_format($m['current_stock']) ?> <?= e($m['unit_label']) ?></span>
            <?php endif; ?>
          </td>

          <!-- Unit Rate -->
          <td class="text-right">
            <span style="font-weight:600"><?= formatCurrency($m['purchase_price_with_gst']) ?></span>
            <div class="text-xs text-muted">/ <?= e($m['unit_label']) ?></div>
          </td>

          <!-- Stock Value -->
          <td class="text-right">
            <span style="font-weight:700;color:#0f172a"><?= formatCurrency($m['val']) ?></span>
          </td>

          <!-- Actions: Photo, History -->
          <td class="text-center">
            <div class="d-flex justify-center align-center gap-1">
              <button type="button" class="btn-icon btn-sm btn-icon-light" 
                      onclick="openUploadPhotoModal(<?= $m['product_id'] ?>, '<?= e(addslashes($m['product_name'])) ?>', '<?= $imgUrl ?>')" 
                      title="Upload Photo">
                <i class="fas fa-camera"></i>
              </button>
              <a href="<?= APP_URL ?>/admin/fashion-kingdom/history.php?variant_id=<?= $m['variant_id'] ?>" 
                 class="btn-icon btn-sm btn-icon-light" title="View Stock History">
                <i class="fas fa-history"></i>
              </a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination -->
  <?php if ($pagination['total_pages'] > 1): ?>
  <div class="card-footer d-flex justify-between align-center p-3">
    <span class="text-muted text-sm">Showing <?= count($materials) ?> of <?= number_format($totalMatching) ?> item(s)</span>
    <div class="pagination">
      <?php for ($p=1; $p<=$pagination['total_pages']; $p++): ?>
        <a href="?page=<?= $p ?>&filter=<?= e($filter) ?>&search=<?= urlencode($search) ?>" class="page-link <?= $p == $page ? 'active' : '' ?>"><?= $p ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- Modal 1: Photo Viewer -->
<div class="modal-overlay" id="imageViewerModal">
  <div class="modal modal-sm" style="text-align:center">
    <div class="modal-header">
      <span class="modal-title" id="modalImageTitle">Material Photo</span>
      <button class="modal-close" onclick="closeFKModal('imageViewerModal')">&times;</button>
    </div>
    <div class="modal-body p-3">
      <img id="modalPreviewImage" src="" alt="Material Preview" style="max-width:100%;max-height:380px;border-radius:8px;object-fit:contain">
      <div id="modalImageSubtitle" class="text-muted text-sm mt-2"></div>
    </div>
  </div>
</div>

<!-- Modal 2: Upload Photo -->
<div class="modal-overlay" id="uploadPhotoModal">
  <div class="modal modal-sm">
    <div class="modal-header">
      <span class="modal-title"><i class="fas fa-camera text-primary mr-1"></i> Add / Change Photo</span>
      <button class="modal-close" onclick="closeFKModal('uploadPhotoModal')">&times;</button>
    </div>
    <form method="POST" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="upload_photo">
      <input type="hidden" name="product_id" id="uploadProdId" value="0">
      <div class="modal-body p-3">
        <p class="text-sm text-dark mb-2">Upload swatch or sample photo for <strong id="uploadProdName"></strong>:</p>
        <div class="text-center mb-3">
          <img id="uploadCurrentThumb" src="" alt="Current" style="width:80px;height:80px;border-radius:8px;object-fit:cover;display:none;margin:0 auto">
        </div>
        <input type="file" name="material_photo" id="materialPhotoInput" class="form-control" accept="image/*" required>
        <span class="text-xs text-muted mt-1 d-block">Supports JPG, PNG, WEBP (Max 2MB)</span>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" onclick="closeFKModal('uploadPhotoModal')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Save Photo</button>
      </div>
    </form>
  </div>
</div>

<script src="<?= APP_URL ?>/assets/js/fk-stock.js"></script>
<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
