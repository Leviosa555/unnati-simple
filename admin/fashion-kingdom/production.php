<?php
/**
 * Fashion Kingdom: Production Cutting & Material Consumption Entry
 * Single Purpose: Log firm batch order, staff size breakdown, auto-deduct cloth & trims, and reconcile yield variance & workshop wastage.
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

function generateConsumptionNo(): string {
    $prefix = 'PRD-' . date('Ym') . '-';
    $last = db()->fetchOne("SELECT consumption_no FROM material_consumptions WHERE consumption_no LIKE ? ORDER BY id DESC LIMIT 1", [$prefix . '%']);
    if ($last) {
        $num = (int)substr($last['consumption_no'], strlen($prefix)) + 1;
    } else {
        $num = 1;
    }
    return $prefix . str_pad((string)$num, 4, '0', STR_PAD_LEFT);
}

$errors = [];
$successMsg = '';

// Handle Material Consumption Entry POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();

    $productionDate    = sanitize($_POST['production_date'] ?? date('Y-m-d'));
    $clientFirm        = sanitize($_POST['client_firm'] ?? '');
    $batchOrderNo      = sanitize($_POST['batch_order_no'] ?? '');
    $uniformCategory   = sanitize($_POST['uniform_category'] ?? '');
    $garmentType       = sanitize($_POST['garment_type'] ?? '');
    $tailorName        = sanitize($_POST['tailor_name'] ?? '');
    $notes             = sanitize($_POST['notes'] ?? '');
    $addToFinished     = !empty($_POST['add_to_finished_stock']);
    $finishedVariantId = (int)($_POST['finished_variant_id'] ?? 0);

    // Yield variance & wastage disposition
    $theoreticalUnits   = (int)($_POST['theoretical_units'] ?? 0);
    $wastageDisposition = sanitize($_POST['wastage_disposition'] ?? 'returned_to_stock');
    $wastageReason      = sanitize($_POST['wastage_reason'] ?? 'Stitching Damage / Seam Tear / Machine Jam');
    $fabricWastedMeters = (float)($_POST['fabric_wasted_meters'] ?? 0.0);
    $fabricReturnedMtrs = (float)($_POST['fabric_returned_meters'] ?? 0.0);
    $wastageNotes       = sanitize($_POST['wastage_notes'] ?? '');

    if (empty($garmentType)) {
        $garmentType = $uniformCategory ?: 'Uniform Garment';
    }
    if (empty($batchOrderNo)) {
        $batchOrderNo = 'SEC-' . date('Ym') . '-' . str_pad((string)rand(10, 999), 2, '0', STR_PAD_LEFT);
    }

    // Process Staff / Guard size breakdown
    $sizesInput    = $_POST['sizes'] ?? [];
    $sizeBreakdown = [];
    $totalUnitsProduced = 0;
    $totalFabricFromSizes = 0.0;

    if (is_array($sizesInput)) {
        foreach ($sizesInput as $s) {
            $sz     = sanitize($s['size'] ?? '');
            $qty    = (int)($s['qty'] ?? 0);
            $meters = (float)($s['meters'] ?? 0);
            $style  = sanitize($s['style'] ?? 'Standard');
            if (!empty($sz) && $qty > 0) {
                $subCloth = round($qty * $meters, 2);
                $totalUnitsProduced += $qty;
                $totalFabricFromSizes += $subCloth;
                $sizeBreakdown[] = [
                    'size'        => $sz,
                    'qty'         => $qty,
                    'meters'      => $meters,
                    'total_cloth' => $subCloth,
                    'style'       => $style
                ];
            }
        }
    }
    $sizeBreakdownJson = !empty($sizeBreakdown) ? json_encode($sizeBreakdown, JSON_UNESCAPED_UNICODE) : null;

    $postedUnits = (int)($_POST['units_produced'] ?? 0);
    $unitsProduced = max($totalUnitsProduced, $postedUnits, 1);

    // Process raw materials consumed
    $items = $_POST['items'] ?? [];

    if (empty($items) || !is_array($items)) {
        $errors[] = 'Please add at least one material that was used (e.g. fabric cloth or buttons).';
    }

    // Validate materials and stock
    $validItems = [];
    $totalFabricAllocated = 0.0;
    $primaryFabricVariantId = null;
    $primaryFabricName = '';

    if (!empty($items) && is_array($items)) {
        foreach ($items as $idx => $it) {
            $variantId = (int)($it['variant_id'] ?? 0);
            $qtyUsed   = (float)($it['qty_used'] ?? 0);
            $role      = sanitize($it['material_role'] ?? 'fabric');
            $unit      = sanitize($it['unit'] ?? 'meters');
            $itemNotes = sanitize($it['notes'] ?? '');

            if (!$variantId || $qtyUsed <= 0) {
                continue; // Skip blank rows
            }

            $vRow = db()->fetchOne(
                "SELECT pv.id, pv.current_stock, pv.sku, p.name AS material_name 
                 FROM product_variants pv 
                 JOIN products p ON pv.product_id = p.id 
                 WHERE pv.id = ? AND pv.status = 'active' AND p.item_type = 'material'",
                [$variantId]
            );

            if (!$vRow) {
                $errors[] = "Material in row #" . ($idx + 1) . " was not found in active inventory.";
                continue;
            }

            if ($vRow['current_stock'] < $qtyUsed) {
                $errors[] = "Insufficient stock for '{$vRow['material_name']}' ({$vRow['sku']}). Available: {$vRow['current_stock']} {$unit}, but attempted to deduct: {$qtyUsed} {$unit}.";
            }

            if ($role === 'fabric') {
                $totalFabricAllocated += $qtyUsed;
                if (!$primaryFabricVariantId) {
                    $primaryFabricVariantId = $variantId;
                    $primaryFabricName      = $vRow['material_name'];
                }
            }

            $validItems[] = [
                'variant_id'    => $variantId,
                'material_role' => $role,
                'qty_used'      => $qtyUsed,
                'unit'          => $unit,
                'notes'         => $itemNotes,
                'material_name' => $vRow['material_name']
            ];
        }
    }

    if (empty($validItems) && empty($errors)) {
        $errors[] = 'Please select at least one raw material from inventory with quantity.';
    }

    if ($theoreticalUnits <= 0 && $totalUnitsProduced > 0) {
        $theoreticalUnits = $totalUnitsProduced;
    }

    // Multi-Material Yield & Wastage Reconciliation Calculation
    $reconPost = $_POST['recon'] ?? [];
    $totalFabricDeduction = 0.0;
    $primaryFabricWasted = 0.0;
    $primaryFabricDisp = 'returned_to_stock';
    $primaryFabricReason = 'Standard Consumption';

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            $consumptionNo = generateConsumptionNo();

            // Insert master consumption record with client firm, batch #, size breakdown & yield variance
            $consumptionId = db()->insert(
                "INSERT INTO material_consumptions 
                 (consumption_no, production_date, client_firm, batch_order_no, uniform_category, garment_type, units_produced, theoretical_units, finished_variant_id, tailor_name, total_fabric_meters, wasted_fabric_meters, wastage_disposition, wastage_reason, size_breakdown, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $consumptionNo,
                    $productionDate,
                    $clientFirm ?: null,
                    $batchOrderNo ?: null,
                    $uniformCategory ?: null,
                    $garmentType,
                    $unitsProduced,
                    $theoreticalUnits,
                    $addToFinished && $finishedVariantId ? $finishedVariantId : null,
                    $tailorName ?: null,
                    0.00,
                    0.00,
                    'returned_to_stock',
                    'Standard Consumption',
                    $sizeBreakdownJson,
                    $notes ?: null,
                    currentUserId()
                ]
            );

            // Process each raw material with individual reconciliation & stock deduction
            foreach ($validItems as $vit) {
                $vid = $vit['variant_id'];
                $r = $reconPost[$vid] ?? null;

                if ($r) {
                    $alloc = (float)($r['allocated_qty'] ?? $vit['qty_used']);
                    $stdNeeded = (float)($r['standard_needed_qty'] ?? $vit['qty_used']);
                    $disp = sanitize($r['disposition'] ?? 'returned_to_stock');
                    $wasted = (float)($r['wasted_qty'] ?? 0.0);
                    $returned = (float)($r['returned_qty'] ?? 0.0);
                    $reason = sanitize($r['reason'] ?? '');
                    $itemNotes = sanitize($r['notes'] ?? '');

                    $surplus = max(0, round($alloc - $stdNeeded, 2));

                    if ($disp === 'returned_to_stock') {
                        $actualLineQtyToDeduct = $stdNeeded;
                        $returned = $surplus;
                        $wasted = 0.0;
                        if (empty($reason)) $reason = "Leftover Unused " . ucfirst($vit['material_role']) . " Returned to Stock";
                    } elseif ($disp === 'scrapped') {
                        $actualLineQtyToDeduct = $alloc;
                        $wasted = $surplus;
                        $returned = 0.0;
                        if (empty($reason)) $reason = "Workshop Scrap / Spoilage";
                    } elseif ($disp === 'split') {
                        if ($wasted + $returned <= 0) {
                            $wasted = $surplus;
                        }
                        $actualLineQtyToDeduct = round($stdNeeded + $wasted, 2);
                        if (empty($reason)) $reason = "Partial Workshop Scrap";
                    } else {
                        $actualLineQtyToDeduct = $vit['qty_used'];
                        $wasted = 0.0;
                        $returned = 0.0;
                    }
                } else {
                    $alloc = $vit['qty_used'];
                    $stdNeeded = $vit['qty_used'];
                    $actualLineQtyToDeduct = $vit['qty_used'];
                    $wasted = 0.0;
                    $returned = 0.0;
                    $disp = 'returned_to_stock';
                    $reason = 'Standard Consumption';
                    $itemNotes = '';
                }

                // If fabric, keep track of master summary stats
                if ($vit['material_role'] === 'fabric') {
                    $totalFabricDeduction += $actualLineQtyToDeduct;
                    $primaryFabricWasted   = $wasted;
                    $primaryFabricDisp     = $disp;
                    $primaryFabricReason   = $reason;
                }

                // Insert into consumption line items
                db()->insert(
                    "INSERT INTO material_consumption_items 
                     (consumption_id, variant_id, material_role, qty_used, unit, notes)
                     VALUES (?, ?, ?, ?, ?, ?)",
                    [
                        $consumptionId,
                        $vit['variant_id'],
                        $vit['material_role'],
                        $actualLineQtyToDeduct,
                        $vit['unit'],
                        $vit['notes'] ?: null
                    ]
                );

                // Deduct stock using standard movement ledger
                $qtyChange = -(int)round($actualLineQtyToDeduct);
                if ($qtyChange == 0 && $actualLineQtyToDeduct > 0) {
                    $qtyChange = -1;
                }

                $firmInfo = $clientFirm ? " for $clientFirm" : "";
                $batchInfo = $batchOrderNo ? " (Batch #$batchOrderNo)" : "";
                $lossNote = ($wasted > 0) ? " [Incl. {$wasted} {$vit['unit']} scrap: {$reason}]" : "";
                $movementNote = "Production: $unitsProduced $garmentType$firmInfo$batchInfo ($consumptionNo) — {$actualLineQtyToDeduct} {$vit['unit']} deducted$lossNote";

                recordStockMovement(
                    $vit['variant_id'],
                    'adjustment',
                    $qtyChange,
                    $consumptionId,
                    'production_consumption',
                    $movementNote,
                    currentUserId()
                );

                // Log detailed wastage / scrap entry if there was a surplus or loss
                if ($wasted > 0 || $returned > 0) {
                    db()->insert(
                        "INSERT INTO material_wastage_logs 
                         (consumption_id, consumption_no, production_date, client_firm, garment_type, tailor_name, units_produced, theoretical_units, variant_id, material_role, material_name, allocated_qty, standard_needed_qty, wasted_qty, returned_qty, unit, disposition, reason, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [
                            $consumptionId,
                            $consumptionNo,
                            $productionDate,
                            $clientFirm ?: null,
                            $garmentType,
                            $tailorName ?: null,
                            $unitsProduced,
                            $theoreticalUnits,
                            $vit['variant_id'],
                            $vit['material_role'],
                            $vit['material_name'],
                            $alloc,
                            $stdNeeded,
                            $wasted,
                            $returned,
                            $vit['unit'],
                            $disp,
                            $reason,
                            $itemNotes ?: $notes ?: null,
                            currentUserId()
                        ]
                    );
                }
            }

            // Update master consumption record with actual fabric totals
            db()->execute(
                "UPDATE material_consumptions 
                 SET total_fabric_meters = ?, wasted_fabric_meters = ?, wastage_disposition = ?, wastage_reason = ? 
                 WHERE id = ?",
                [
                    $totalFabricDeduction ?: $totalFabricAllocated,
                    $primaryFabricWasted,
                    $primaryFabricDisp,
                    $primaryFabricReason,
                    $consumptionId
                ]
            );

            // Optional: If adding finished product to Unnatti boutique inventory
            if ($addToFinished && $finishedVariantId > 0) {
                $fVar = db()->fetchOne("SELECT pv.id, p.name FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE pv.id=?", [$finishedVariantId]);
                if ($fVar) {
                    recordStockMovement(
                        $finishedVariantId,
                        'adjustment',
                        $unitsProduced,
                        $consumptionId,
                        'production_finished',
                        "Produced: $unitsProduced pcs via Fashion Kingdom ($consumptionNo)",
                        currentUserId()
                    );
                }
            }

            db()->commit();

            logActivity("Recorded production: $consumptionNo ($unitsProduced $garmentType for " . ($clientFirm ?: 'Order') . ", Wasted: {$fabricWastedMeters}m)", 'production', $consumptionId, 'production');
            
            $flashMsg = "Production batch <strong>$consumptionNo</strong> for <strong>" . ($clientFirm ?: 'Order') . "</strong> recorded successfully!";
            if ($fabricWastedMeters > 0) {
                $flashMsg .= " Logged <strong>{$fabricWastedMeters}m</strong> to the <a href='" . APP_URL . "/admin/fashion-kingdom/wastage.php' style='color:#1d4ed8;text-decoration:underline'>Wastage Ledger</a> ({$wastageReason}).";
            } elseif ($fabricReturnedMtrs > 0) {
                $flashMsg .= " Salvaged <strong>{$fabricReturnedMtrs}m</strong> of unused cloth back into live inventory.";
            }
            $_SESSION['flash_success'] = $flashMsg;

            header('Location: ' . APP_URL . '/admin/fashion-kingdom/production.php');
            exit;

        } catch (Exception $e) {
            db()->rollBack();
            $errors[] = 'Error saving consumption entry: ' . $e->getMessage();
        }
    }
}

// Fetch active raw materials for stock picker
$rawMaterials = db()->fetchAll("
    SELECT 
        pv.id,
        pv.sku,
        pv.size,
        pv.current_stock,
        p.name AS material_name,
        c.name AS category_name,
        p.image
    FROM product_variants pv
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE pv.status = 'active'
      AND p.status = 'active'
      AND p.item_type = 'material'
    ORDER BY p.name ASC, pv.size ASC
");

// Fetch active boutique finished products
$boutiqueVariants = db()->fetchAll("
    SELECT pv.id, pv.sku, pv.size, pv.current_stock, p.name AS product_name
    FROM product_variants pv
    JOIN products p ON pv.product_id = p.id
    WHERE pv.status = 'active'
      AND p.status = 'active'
      AND p.item_type = 'product'
    ORDER BY p.name ASC, pv.size ASC
");

$allRawMaterialsJson = json_encode(array_map(function($m) {
    $isFabric = (stripos($m['material_name'], 'fabric') !== false || stripos($m['material_name'], 'cloth') !== false || stripos($m['size'] ?? '', 'meter') !== false);
    return [
        'id'            => (int)$m['id'],
        'sku'           => $m['sku'],
        'material_name' => $m['material_name'],
        'size'          => $m['size'] ?? '',
        'current_stock' => (float)$m['current_stock'],
        'unit'          => $isFabric ? 'meters' : 'pieces',
        'category'      => $m['category_name'] ?? 'Material'
    ];
}, $rawMaterials), JSON_UNESCAPED_UNICODE);

$flashSuccess = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$pageTitle  = 'Batch Order & Material Consumption Entry';
$activePage = 'fk_production';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Production Entry']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<style>
/* Exact styling matching reference screenshots */
.fk-entry-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 1px 4px rgba(0,0,0,0.04);
  margin-bottom: 24px;
}
.fk-entry-card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
  background: #ffffff;
}
.fk-entry-card-header .header-title {
  font-size: 1.05rem;
  font-weight: 700;
  color: #0f172a;
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 2px;
}
.fk-entry-card-header .header-subtitle {
  font-size: 0.82rem;
  color: #64748b;
}
.fk-hub-badge {
  background: #eff6ff;
  color: #1d4ed8;
  font-weight: 700;
  padding: 6px 14px;
  border-radius: 20px;
  font-size: 0.82rem;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}
.fk-section-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 20px;
  margin-bottom: 24px;
}
.fk-section-box-white {
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  padding: 20px;
  margin-bottom: 24px;
  box-shadow: 0 1px 3px rgba(0,0,0,0.03);
}
.fk-section-title {
  font-size: 0.95rem;
  font-weight: 700;
  color: #0f172a;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  gap: 8px;
}
.fk-grid-3 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 16px;
}
.fk-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.88rem;
}
.fk-table thead tr {
  background: #f8fafc;
  color: #334155;
  border-top: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
}
.fk-table th {
  padding: 10px 12px;
  font-size: 0.75rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: #475569;
}
.fk-table td {
  padding: 10px 12px;
  vertical-align: middle;
  border-bottom: 1px solid #f1f5f9;
}
.fk-totals-bar {
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  border-radius: 8px;
  padding: 14px 20px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 16px;
}
.btn-auto-calculate {
  background: #2563eb;
  color: #ffffff;
  font-weight: 700;
  font-size: 0.88rem;
  padding: 8px 18px;
  border-radius: 6px;
  border: none;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  box-shadow: 0 2px 4px rgba(37,99,235,0.25);
  cursor: pointer;
  transition: all 0.15s ease;
}
.btn-auto-calculate:hover {
  background: #1d4ed8;
  color: #ffffff;
  box-shadow: 0 4px 10px rgba(37,99,235,0.35);
}

/* Section 4: Reconciliation Option Cards */
.recon-option-card {
  border: 1.5px solid #cbd5e1;
  border-radius: 8px;
  padding: 12px 14px;
  cursor: pointer;
  display: flex;
  align-items: flex-start;
  gap: 12px;
  background: #ffffff;
  transition: all 0.15s ease;
}
.recon-option-card:hover {
  border-color: #2563eb;
  background: #f8fafc;
}
.recon-option-card.active {
  border-color: #2563eb;
  background: #eff6ff;
  box-shadow: 0 0 0 2px rgba(37,99,235,0.18);
}
.mat-pill {
  cursor: pointer;
  background: #f1f5f9;
  color: #334155;
  border: 1px solid #cbd5e1;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 0.78rem;
  font-weight: 500;
  transition: all 0.15s ease;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  user-select: none;
}
.mat-pill:hover {
  background: #e2e8f0;
  border-color: #94a3b8;
  color: #0f172a;
}
.mat-pill.active {
  background: #dc2626;
  color: #ffffff;
  border-color: #b91c1c;
  font-weight: 600;
}
</style>

<div class="page-header d-flex justify-between align-center mb-3">
  <div>
    <h1 class="page-title"><i class="fas fa-cut text-danger mr-2"></i>Record Production &amp; Cutting</h1>
    <p class="page-subtitle">Log finished uniform cuts, staff sizing &amp; auto-deduct raw materials from stock</p>
  </div>
  <div class="d-flex align-center gap-2">
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/wastage.php" class="btn btn-outline-danger"><i class="fas fa-trash-alt mr-1"></i> Wastage Ledger</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/estimator.php" class="btn btn-outline-primary"><i class="fas fa-calculator mr-1"></i> Open Estimator</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/history.php" class="btn btn-outline-secondary"><i class="fas fa-history mr-1"></i> Stock History</a>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/index.php" class="btn btn-light"><i class="fas fa-arrow-left mr-1"></i> Home</a>
  </div>
</div>

<?php if (!empty($flashSuccess)): ?>
<div class="alert alert-success mb-3">
  <i class="fas fa-check-circle mr-1"></i> <?= $flashSuccess ?>
</div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger mb-3">
  <ul class="mb-0 pl-3">
    <?php foreach ($errors as $err): ?>
      <li><?= e($err) ?></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<div class="fk-entry-card" id="consumptionFormCard">
  <!-- Top Header Matching Screenshot 1 -->
  <div class="fk-entry-card-header">
    <div>
      <div class="header-title">
        <i class="fas fa-clipboard-check text-primary"></i> Batch Order &amp; Material Consumption Entry
      </div>
      <div class="header-subtitle">
        Record firm batch order, staff size breakdown &amp; auto-deduct cloth, buttons, canvas, zips &amp; hooks
      </div>
    </div>
    <span class="fk-hub-badge">
      <i class="fas fa-building"></i> Fashion Kingdom Institutional Hub
    </span>
  </div>

  <div class="card-body p-4">
    <form method="POST" id="consumptionForm">
      <?= csrfField() ?>

      <!-- ================================================================= -->
      <!-- 1. Client Firm & Batch Order Details (Screenshot 1)                -->
      <!-- ================================================================= -->
      <div class="fk-section-box">
        <h4 class="fk-section-title">
          <i class="fas fa-building text-primary"></i> 1. Client Firm &amp; Batch Order Details
        </h4>
        
        <div class="fk-grid-3" style="margin-bottom:16px">
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Client / Institution / Firm Name <span class="text-danger">*</span></label>
            <input type="text" name="client_firm" id="formClientFirm" class="form-control" placeholder="e.g. G4S Security Agency, Apollo Hospital, Raymond Retail..." list="firmSuggestions" value="<?= e($_POST['client_firm'] ?? '') ?>" required>
            <datalist id="firmSuggestions">
              <option value="G4S Security Agency">
              <option value="SIS Security Group">
              <option value="Apollo Hospitals">
              <option value="Max Healthcare">
              <option value="St. Xavier's School">
              <option value="Delhi Public School">
              <option value="Tata Motors Security Wing">
              <option value="City Hospital">
            </datalist>
          </div>

          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Batch Order Number</label>
            <input type="text" name="batch_order_no" id="formBatchOrderNo" class="form-control" placeholder="e.g. SEC-<?= date('Ym') ?>-01" value="<?= e($_POST['batch_order_no'] ?? '') ?>" style="font-weight:700;color:#1e40af">
          </div>

          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Uniform Category <span class="text-danger">*</span></label>
            <select name="uniform_category" id="formUniformCategory" class="form-select" onchange="onUniformCategoryChange(this.value)" style="font-weight:600" required>
              <option value="" selected>-- Select Uniform Category --</option>
              <option value="Security Guard Uniform (Full Sleeve Shirt)">Security Guard Uniform (Full Sleeve Shirt)</option>
              <option value="Security Guard Uniform (Half Sleeve Shirt)">Security Guard Uniform (Half Sleeve Shirt)</option>
              <option value="Security Guard Trouser / Pant">Security Guard Trouser / Pant</option>
              <option value="Security Guard Set (Shirt + Pant)">Security Guard Set (Shirt + Pant)</option>
              <option value="Doctor / Hospital Apron">Doctor / Hospital Apron</option>
              <option value="Nurse Medical Scrub Suit">Nurse Medical Scrub Suit</option>
              <option value="Corporate Executive Uniform">Corporate Executive Uniform</option>
              <option value="School Uniform">School Uniform</option>
              <option value="Custom Uniform Order">Custom Uniform Order</option>
            </select>
          </div>
        </div>

        <div class="fk-grid-3">
          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Production Date <span class="text-danger">*</span></label>
            <input type="date" name="production_date" class="form-control" value="<?= e($_POST['production_date'] ?? date('Y-m-d')) ?>" required>
          </div>

          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Garment Type Identifier</label>
            <input type="text" name="garment_type" id="formGarmentType" class="form-control" value="<?= e($_POST['garment_type'] ?? '') ?>" placeholder="e.g. Full Sleeve Shirt, Apron, Trouser">
          </div>

          <div class="form-group mb-0">
            <label class="form-label" style="font-weight:600">Tailor / Master / Unit</label>
            <input type="text" name="tailor_name" id="formTailorName" class="form-control" value="<?= e($_POST['tailor_name'] ?? '') ?>" placeholder="e.g. Master Ramesh / Cutting Table 1">
          </div>
        </div>
      </div>

      <!-- ================================================================= -->
      <!-- 2. Staff / Guard Size Breakdown & Cutting Requirements (Screenshot 2) -->
      <!-- ================================================================= -->
      <div class="fk-section-box-white">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
          <div>
            <h4 class="fk-section-title" style="margin-bottom:2px">
              <i class="fas fa-chart-bar text-primary"></i> 2. Staff / Guard Size Breakdown &amp; Cutting Requirements
            </h4>
            <span style="font-size:0.8rem;color:#64748b">Different security guards or staff require different sizes (e.g. 38 @ 1.55m, 40 @ 1.70m, 42 @ 1.85m)</span>
          </div>
          <button type="button" class="btn btn-sm btn-outline-primary" onclick="addSizeRow()" style="font-weight:600">
            <i class="fas fa-plus mr-1"></i> + Add Size Row
          </button>
        </div>

        <div class="table-wrapper mb-3" style="overflow-x:auto">
          <table class="fk-table" id="sizeBreakdownTable">
            <thead>
              <tr style="background:#f1f5f9;color:#334155">
                <th style="width:22%">Size / Collar</th>
                <th style="width:20%">Sleeve / Cut</th>
                <th style="width:18%" class="text-center">Staff / Guards (Qty)</th>
                <th style="width:18%" class="text-center">Cloth / Piece (Meters)</th>
                <th style="width:17%" class="text-right">Subtotal Cloth</th>
                <th style="width:5%" class="text-center"></th>
              </tr>
            </thead>
            <tbody id="sizeRowsContainer">
              <tr id="sizeEmptyPlaceholder">
                <td colspan="6" class="text-center text-muted py-4" style="font-size:0.85rem">
                  <i class="fas fa-info-circle mr-1"></i> No size breakdown rows added yet. Click <strong>'+ Add Size Row'</strong> above or apply from the Estimator.
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Size Breakdown Totals Bar -->
        <div class="fk-totals-bar">
          <div style="display:flex;align-items:center;gap:24px;flex-wrap:wrap">
            <div>
              <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;display:block">Total Units to Produce:</span>
              <div style="font-size:1.35rem;font-weight:800;color:#1e40af" id="totalSizeUnitsDisplay">0 pcs</div>
              <input type="hidden" name="units_produced" id="formUnitsProduced" value="0">
            </div>
            <div style="border-left:1px solid #cbd5e1;padding-left:24px">
              <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;display:block">Total Fabric Needed:</span>
              <div style="font-size:1.35rem;font-weight:800;color:#059669" id="totalSizeClothDisplay">0.00 m</div>
            </div>
          </div>
          <div>
            <button type="button" id="btnAutoCalculateTrims" class="btn-auto-calculate" onclick="autoCalculateTrimsFromBreakdown()">
              <i class="fas fa-bolt"></i> ⚡ Auto-Calculate Required Trims &amp; Raw Materials
            </button>
          </div>
        </div>
      </div>

      <div class="form-group" style="margin-bottom:24px">
        <label class="form-label" style="font-weight:600;font-size:0.9rem">Cutting &amp; Batch Production Notes</label>
        <input type="text" name="notes" class="form-control" placeholder="e.g. Batch order for 50 security guards — Navy blue twill with pre-cut collar canvas" value="<?= e($_POST['notes'] ?? '') ?>">
      </div>

      <!-- Optional Link to Unnatti Boutique Finished Garment -->
      <div style="background:#f1f5f9;border-radius:8px;padding:12px 16px;margin-bottom:24px;border:1px solid #e2e8f0">
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;margin-bottom:0;font-weight:600;font-size:0.88rem;color:#1e293b">
          <input type="checkbox" name="add_to_finished_stock" id="chkAddToFinished" value="1" onchange="toggleFinishedProductSelect(this.checked)">
          <span><i class="fas fa-store text-primary mr-1"></i> Also automatically add finished garments to Unnatti Boutique inventory?</span>
        </label>
        <div id="finishedProductBox" style="display:none;margin-top:10px">
          <label class="form-label text-xs" style="font-weight:600">Select Unnatti Ready Product / Size to increase stock:</label>
          <select name="finished_variant_id" class="form-select" style="background:#ffffff">
            <option value="">Select Boutique Finished Product...</option>
            <?php foreach ($boutiqueVariants as $bv): ?>
            <option value="<?= $bv['id'] ?>">
              <?= e($bv['product_name']) ?> — Size: <?= e($bv['size']) ?> (<?= e($bv['sku']) ?>) — Current Stock: <?= $bv['current_stock'] ?>
            </option>
            <?php endforeach; ?>
          </select>
          <small class="text-muted"><i class="fas fa-info-circle"></i> Once saved, this adds the produced pieces directly to the shop ready inventory for customer billing.</small>
        </div>
      </div>

      <!-- ================================================================= -->
      <!-- 3. Materials Consumed & Auto-Deducted from Stock (Screenshot 3)    -->
      <!-- ================================================================= -->
      <div style="margin-bottom:24px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px">
          <div>
            <label class="form-label mb-0" style="font-weight:700;font-size:0.95rem;color:#0f172a;display:flex;align-items:center;gap:8px">
              <i class="fas fa-layer-group text-primary"></i> 3. Materials Consumed &amp; Auto-Deducted from Stock
            </label>
            <div style="font-size:0.8rem;color:#64748b">Cloth, buttons, collar canvas, waist canvas, zips and hooks deducted from live inventory</div>
          </div>
          <button type="button" class="btn btn-sm btn-outline-primary" onclick="addMaterialRow()" style="font-weight:600">
            <i class="fas fa-plus mr-1"></i> + Add Another Material / Trim
          </button>
        </div>

        <div class="table-wrapper" style="overflow-x:auto">
          <table class="fk-table" id="consumedItemsTable">
            <thead>
              <tr style="background:#f8fafc;color:#334155">
                <th style="width:25%">Material Type</th>
                <th style="width:35%">Select Raw Material from Stock</th>
                <th style="width:20%">Quantity / Meters Used</th>
                <th style="width:15%">Unit</th>
                <th style="width:5%" class="text-center"></th>
              </tr>
            </thead>
            <tbody id="materialRowsContainer">
              <tr id="materialEmptyPlaceholder">
                <td colspan="5" class="text-center text-muted py-4" style="font-size:0.85rem">
                  <i class="fas fa-info-circle mr-1"></i> No materials added yet. Click <strong>'Add Another Material / Trim'</strong> or use <strong>'⚡ Auto-Calculate Required Trims'</strong> above.
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- ================================================================= -->
      <!-- 4. Production Yield & Wastage Reconciliation (Variance Tracker)   -->
      <!-- ================================================================= -->
      <div id="yieldReconciliationCard" style="background:#ffffff;border:1.5px solid #cbd5e1;border-radius:10px;padding:20px;margin-bottom:24px;box-shadow:0 2px 6px rgba(0,0,0,0.03);display:none">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
          <div>
            <h4 class="fk-section-title" style="margin-bottom:2px;color:#0f172a">
              <i class="fas fa-balance-scale text-warning mr-1"></i> 4. Production Yield &amp; Material Variance Reconciliation
            </h4>
            <span style="font-size:0.8rem;color:#64748b">Account for raw fabric yield and shop floor trims (buttons, canvas, zips) for this batch</span>
          </div>
          <div id="yieldEfficiencyBadge"></div>
        </div>

        <!-- 3 Yield Metrics Comparison Bar for Primary Fabric -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px;margin-bottom:18px">
          <div>
            <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;display:block">1. Fabric Allocated:</span>
            <div style="font-size:1.25rem;font-weight:800;color:#1e40af" id="reconAllocatedDisplay">0.00 m</div>
            <small class="text-muted" id="reconAllocatedHint">~0 garments possible</small>
          </div>
          <div>
            <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;display:block">2. Finished Uniforms Produced:</span>
            <div style="font-size:1.25rem;font-weight:800;color:#059669" id="reconActualDisplay">0 pcs</div>
            <small class="text-muted" id="reconActualNeededHint">Requires 0.00 m cloth</small>
          </div>
          <div>
            <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;display:block">3. Unaccounted Cloth Variance:</span>
            <div style="font-size:1.25rem;font-weight:800;color:#d97706" id="reconVarianceDisplay">0.00 m</div>
            <small class="text-muted" id="reconVarianceGarmentsHint">0 garments difference</small>
          </div>
        </div>

        <!-- Fabric Reconciliation Box (The Major Cost Item) -->
        <div id="reconFabricBox" style="margin-bottom:18px">
          <div style="font-weight:700;font-size:0.92rem;color:#1e293b;margin-bottom:10px;display:flex;align-items:center;gap:6px">
            <i class="fas fa-scroll text-primary"></i> <span id="reconFabricQuestionText">Where did the remaining cloth go?</span>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:12px;margin-bottom:12px">
            <!-- Option 1: Return Leftovers to Stock -->
            <label class="recon-option-card active" id="cardOptReturned" onclick="selectFabricDisposition('returned_to_stock')">
              <input type="radio" name="fabric_disp_radio" value="returned_to_stock" checked style="margin-top:3px">
              <div>
                <div style="font-weight:700;font-size:0.86rem;color:#047857;margin-bottom:3px">🟢 Leftover Rolled &amp; Returned to Shelf</div>
                <small style="color:#475569;display:block;font-size:0.76rem">Unused cloth remains on roll. Deduct only exact cloth used for garments.</small>
              </div>
            </label>

            <!-- Option 2: Workshop Scrap / Cutting Loss -->
            <label class="recon-option-card" id="cardOptScrapped" onclick="selectFabricDisposition('scrapped')">
              <input type="radio" name="fabric_disp_radio" value="scrapped" style="margin-top:3px">
              <div>
                <div style="font-weight:700;font-size:0.86rem;color:#b91c1c;margin-bottom:3px">🔴 Damaged / Wasted in Workshop</div>
                <small style="color:#475569;display:block;font-size:0.76rem">Full cloth consumed or spoiled in cutting/stitching. Deduct full cloth &amp; log scrap.</small>
              </div>
            </label>

            <!-- Option 3: Partial Split -->
            <label class="recon-option-card" id="cardOptSplit" onclick="selectFabricDisposition('split')">
              <input type="radio" name="fabric_disp_radio" value="split" style="margin-top:3px">
              <div>
                <div style="font-weight:700;font-size:0.86rem;color:#b45309;margin-bottom:3px">🟡 Partial Split</div>
                <small style="color:#475569;display:block;font-size:0.76rem">Specify exact meters returned to shelf vs meters scrapped.</small>
              </div>
            </label>
          </div>

          <!-- Fabric Scrap Details Sub-box (Shown when Scrapped or Split) -->
          <div id="fabricWastageDetailsBox" style="display:none;background:#fff1f2;border:1px solid #fecdd3;border-radius:8px;padding:12px;margin-bottom:14px">
            <div style="font-size:0.83rem;font-weight:700;color:#9f1239;margin-bottom:6px">
              <i class="fas fa-exclamation-triangle mr-1"></i> Specify Why Fabric Was Lost:
            </div>

            <!-- Split meters inputs -->
            <div id="fabricSplitInputsRow" style="display:none;margin-bottom:10px">
              <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                <div>
                  <label class="form-label text-xs" style="font-weight:700;color:#047857">Meters Returned to Shelf (m):</label>
                  <input type="number" step="0.05" min="0" id="fabricReturnedMetersInp" class="form-control form-control-sm" value="0.00" oninput="onFabricSplitChange()">
                </div>
                <div>
                  <label class="form-label text-xs" style="font-weight:700;color:#b91c1c">Meters Scrapped / Lost (m):</label>
                  <input type="number" step="0.05" min="0" id="fabricWastedMetersInp" class="form-control form-control-sm" value="0.00" oninput="onFabricSplitChange()">
                </div>
              </div>
            </div>

            <!-- Fabric Reason Pills -->
            <div style="margin-bottom:8px">
              <label class="form-label text-xs" style="font-weight:600;color:#4c0519">Select Primary Reason:</label>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                <span class="mat-pill active" onclick="setFabricReason('🧵 Stitching Damage / Machine Jam', this)">🧵 Stitching Damage / Machine Jam</span>
                <span class="mat-pill" onclick="setFabricReason('✂️ Cutting Table Miscut', this)">✂️ Cutting Table Miscut</span>
                <span class="mat-pill" onclick="setFabricReason('⚠️ Mill Fabric Flaw / Stain', this)">⚠️ Mill Fabric Flaw / Stain</span>
                <span class="mat-pill" onclick="setFabricReason('✂️ End-of-Roll Remnant Bit', this)">✂️ End-of-Roll Remnant Bit</span>
                <span class="mat-pill" onclick="setFabricReason('👕 Sample / Alteration Loss', this)">👕 Sample / Alteration Loss</span>
              </div>
            </div>

            <div>
              <input type="text" id="fabricNotesInp" class="form-control form-control-sm" placeholder="Notes (e.g. 2 shirts got tripped on sewing machine #2)">
            </div>
          </div>
        </div>

        <!-- Trims Compact Table (Buttons, Canvas, Zips) -->
        <div id="reconTrimsSection" style="margin-top:16px;border-top:1px dashed #cbd5e1;padding-top:14px;display:none">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
            <div style="font-weight:700;font-size:0.88rem;color:#1e293b;display:flex;align-items:center;gap:6px">
              <i class="fas fa-boxes text-muted"></i> Trims &amp; Accessories Reconciliation (Buttons, Canvas, Zips)
            </div>
            <span class="badge" style="background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;font-size:0.75rem">
              ✓ Surplus Trims Auto-Returned to Store by Default
            </span>
          </div>

          <div class="table-wrapper" style="overflow-x:auto">
            <table class="table table-sm" style="width:100%;font-size:0.84rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;margin-bottom:0">
              <thead>
                <tr style="color:#64748b;font-size:0.74rem;text-transform:uppercase">
                  <th style="width:28%">Material Item</th>
                  <th style="width:20%">Issued vs Std Needed</th>
                  <th style="width:16%">Surplus</th>
                  <th style="width:36%">Status &amp; Broken / Damaged Adjustments</th>
                </tr>
              </thead>
              <tbody id="reconTrimsTableBody">
                <!-- Dynamically populated rows -->
              </tbody>
            </table>
          </div>
        </div>

        <!-- Hidden input to pass theoretical calculation -->
        <input type="hidden" name="theoretical_units" id="reconTheoreticalUnitsInput" value="0">
        <div id="reconHiddenInputsContainer"></div>
      </div>

      <div class="d-flex justify-between align-center mt-3 pt-3" style="border-top:1px solid #e2e8f0;padding-top:18px">
        <div class="text-muted" style="font-size:0.83rem;display:flex;align-items:center;gap:6px">
          <i class="fas fa-shield-alt text-success"></i> Stock will be deducted automatically from Fashion Kingdom inventory with full audit ledger tracking.
        </div>
        <button type="submit" class="btn btn-primary btn-lg" style="font-weight:700;padding:10px 24px;border-radius:8px">
          <i class="fas fa-check-circle mr-1"></i> Record Material Used &amp; Deduct Stock
        </button>
      </div>
    </form>
  </div>
</div>

<script>
const ALL_RAW_MATERIALS = <?= $allRawMaterialsJson ?>;
let sizeRowIdx = 0;
let matRowIdx = 0;

function toggleFinishedProductSelect(checked) {
  const box = document.getElementById('finishedProductBox');
  if (box) box.style.display = checked ? 'block' : 'none';
}

function onUniformCategoryChange(cat) {
  const gTypeInp = document.getElementById('formGarmentType');
  if (gTypeInp && (!gTypeInp.value || gTypeInp.value.includes('Uniform') || gTypeInp.value.includes('Shirt') || gTypeInp.value.includes('Apron') || gTypeInp.value.includes('Pant') || gTypeInp.value.includes('Trouser'))) {
    if (cat.includes('Full Sleeve')) gTypeInp.value = 'Security Guard Full Sleeve Shirt';
    else if (cat.includes('Half Sleeve')) gTypeInp.value = 'Security Guard Half Sleeve Shirt';
    else if (cat.includes('Trouser') || cat.includes('Pant')) gTypeInp.value = 'Security Guard Trouser';
    else if (cat.includes('Set')) gTypeInp.value = 'Security Guard Set (Shirt + Trouser)';
    else if (cat.includes('Apron')) gTypeInp.value = 'Doctor / Hospital Apron';
    else if (cat.includes('Scrub')) gTypeInp.value = 'Nurse Scrub Suit';
    else if (cat) gTypeInp.value = cat;
  }

  // Adjust default meters per piece in existing size rows
  const container = document.getElementById('sizeRowsContainer');
  let defaultMeters = 1.70;
  if (cat.includes('Half Sleeve')) defaultMeters = 1.40;
  else if (cat.includes('Trouser') || cat.includes('Pant')) defaultMeters = 1.25;
  else if (cat.includes('Set')) defaultMeters = 2.95;
  else if (cat.includes('Apron')) defaultMeters = 2.20;

  if (container) {
    container.querySelectorAll('tr').forEach(tr => {
      if (tr.id === 'sizeEmptyPlaceholder') return;
      const meterInp = tr.querySelector('.size-meter-input');
      if (meterInp) {
        meterInp.value = defaultMeters.toFixed(2);
      }
    });
  }
  recalcSizeTotals();
}

// ── Dynamic Staff / Guard Size Rows ─────────────────────────────────────────
function addSizeRow(size = '', qty = 10, meters = 1.70, style = 'Full Sleeve') {
  const placeholder = document.getElementById('sizeEmptyPlaceholder');
  if (placeholder) placeholder.remove();

  sizeRowIdx++;
  const container = document.getElementById('sizeRowsContainer');

  const standardSizes = [
    { label: '36 (XS)', m: 1.50 },
    { label: '38 (S)', m: 1.55 },
    { label: '40 (M)', m: 1.70 },
    { label: '42 (L)', m: 1.85 },
    { label: '44 (XL)', m: 2.00 },
    { label: '46 (XXL)', m: 2.15 },
    { label: 'Free Size', m: 1.70 },
    { label: 'Custom', m: 1.70 }
  ];

  let sizeOptions = '';
  standardSizes.forEach(s => {
    const isSel = (size && size === s.label) ? ' selected' : (!size && s.label === '40 (M)' ? ' selected' : '');
    sizeOptions += `<option value="${s.label}" data-default-meter="${s.m}" ${isSel}>${s.label}</option>`;
  });

  const tr = document.createElement('tr');
  tr.id = 'size-row-' + sizeRowIdx;
  tr.innerHTML = `
    <td>
      <select name="sizes[${sizeRowIdx}][size]" class="form-select form-select-sm" onchange="onSizeSelectChange(${sizeRowIdx}, this)" style="font-weight:600">
        ${sizeOptions}
      </select>
    </td>
    <td>
      <select name="sizes[${sizeRowIdx}][style]" class="form-select form-select-sm" onchange="onSizeStyleChange(${sizeRowIdx}, this)">
        <option value="Full Sleeve" ${style === 'Full Sleeve' ? 'selected' : ''}>Full Sleeve</option>
        <option value="Half Sleeve" ${style === 'Half Sleeve' ? 'selected' : ''}>Half Sleeve</option>
        <option value="Standard" ${style === 'Standard' ? 'selected' : ''}>Standard</option>
      </select>
    </td>
    <td>
      <input type="number" name="sizes[${sizeRowIdx}][qty]" class="form-control form-control-sm text-center size-qty-input"
             min="1" step="1" value="${qty}" oninput="recalcSizeTotals()" style="font-weight:700">
    </td>
    <td>
      <input type="number" name="sizes[${sizeRowIdx}][meters]" class="form-control form-control-sm text-center size-meter-input"
             min="0.1" step="0.05" value="${parseFloat(meters).toFixed(2)}" oninput="recalcSizeTotals()">
    </td>
    <td class="text-right" style="font-weight:700;color:#059669">
      <span class="size-subtotal-cloth">${(qty * meters).toFixed(2)}</span> m
    </td>
    <td class="text-center">
      <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeSizeRow(${sizeRowIdx})" title="Remove size">
        <i class="fas fa-times"></i>
      </button>
    </td>
  `;

  container.appendChild(tr);
  recalcSizeTotals();
}

function onSizeSelectChange(idx, el) {
  const tr = document.getElementById('size-row-' + idx);
  if (!tr) return;
  const opt = el.options[el.selectedIndex];
  const cat = document.getElementById('formUniformCategory')?.value || '';
  let m = parseFloat(opt.getAttribute('data-default-meter')) || 1.70;

  if (cat.includes('Half Sleeve')) m = Math.max(1.1, m - 0.30);
  else if (cat.includes('Trouser') || cat.includes('Pant')) m = 1.25;
  else if (cat.includes('Set')) m = m + 1.25;

  const mInp = tr.querySelector('.size-meter-input');
  if (mInp) mInp.value = m.toFixed(2);
  recalcSizeTotals();
}

function onSizeStyleChange(idx, el) {
  const tr = document.getElementById('size-row-' + idx);
  if (!tr) return;
  const style = el.value;
  const mInp = tr.querySelector('.size-meter-input');
  if (mInp) {
    let cur = parseFloat(mInp.value) || 1.70;
    if (style === 'Half Sleeve' && cur >= 1.6) cur = 1.40;
    else if (style === 'Full Sleeve' && cur < 1.6) cur = 1.70;
    mInp.value = cur.toFixed(2);
  }
  recalcSizeTotals();
}

function removeSizeRow(idx) {
  const el = document.getElementById('size-row-' + idx);
  if (el) el.remove();
  const container = document.getElementById('sizeRowsContainer');
  if (container && container.querySelectorAll('tr').length === 0) {
    container.innerHTML = `
      <tr id="sizeEmptyPlaceholder">
        <td colspan="6" class="text-center text-muted py-4" style="font-size:0.85rem">
          <i class="fas fa-info-circle mr-1"></i> No size breakdown rows added yet. Click <strong>'+ Add Size Row'</strong> above or apply from the Estimator.
        </td>
      </tr>
    `;
  }
  recalcSizeTotals();
}

function recalcSizeTotals() {
  const container = document.getElementById('sizeRowsContainer');
  let totalUnits = 0;
  let totalCloth = 0.0;

  if (container) {
    container.querySelectorAll('tr').forEach(tr => {
      if (tr.id === 'sizeEmptyPlaceholder') return;
      const qty = parseInt(tr.querySelector('.size-qty-input')?.value, 10) || 0;
      const meter = parseFloat(tr.querySelector('.size-meter-input')?.value) || 0;
      const sub = Math.round(qty * meter * 100) / 100;
      const subEl = tr.querySelector('.size-subtotal-cloth');
      if (subEl) subEl.textContent = sub.toFixed(2);

      totalUnits += qty;
      totalCloth += sub;
    });
  }

  const unitsDisp = document.getElementById('totalSizeUnitsDisplay');
  const clothDisp = document.getElementById('totalSizeClothDisplay');
  const formUnits = document.getElementById('formUnitsProduced');

  if (unitsDisp) unitsDisp.textContent = totalUnits + ' pcs';
  if (clothDisp) clothDisp.textContent = totalCloth.toFixed(2) + ' m';
  if (formUnits) formUnits.value = totalUnits;

  calcVarianceReconciliation();
}

// ── Auto-Calculate Raw Materials from Size Breakdown ─────────────────────────
function autoCalculateTrimsFromBreakdown() {
  recalcSizeTotals();
  const totalUnits = parseInt(document.getElementById('formUnitsProduced')?.value, 10) || 0;
  const totalCloth = parseFloat(document.getElementById('totalSizeClothDisplay')?.textContent) || 0;
  const uCat = document.getElementById('formUniformCategory')?.value || 'Security Guard Uniform';

  if (totalUnits <= 0) {
    if (typeof showToast === 'function') {
      showToast('Please add at least one size row with quantity before auto-calculating trims.', 'warning');
    } else {
      alert('Please add at least one size row with quantity before auto-calculating trims.');
    }
    return;
  }

  // Clear existing items table
  const container = document.getElementById('materialRowsContainer');
  container.innerHTML = '';
  matRowIdx = 0;

  // 1. Select primary fabric
  const fabricItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('fabric') || m.material_name.toLowerCase().includes('cloth') || (m.unit && m.unit.toLowerCase().includes('meter')));
  const fabricId = fabricItem ? fabricItem.id : (ALL_RAW_MATERIALS[0]?.id || '');
  addMaterialRow('fabric', fabricId, totalCloth > 0 ? totalCloth.toFixed(2) : (totalUnits * 1.70).toFixed(2), 'meters', `Cloth covers all body, collar, cuffs & pockets for ${totalUnits} uniforms`);

  // 2. Buttons
  let buttonsPerGarment = 0;
  if (uCat.includes('Full Sleeve')) buttonsPerGarment = 11;
  else if (uCat.includes('Half Sleeve')) buttonsPerGarment = 8;
  else if (uCat.includes('Apron')) buttonsPerGarment = 5;
  else if (uCat.includes('Set')) buttonsPerGarment = 11;
  else if (uCat.includes('Trouser') || uCat.includes('Pant')) buttonsPerGarment = 0;
  else buttonsPerGarment = 10;

  if (buttonsPerGarment > 0) {
    const totalButtons = totalUnits * buttonsPerGarment;
    const btnItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('button'));
    if (btnItem) {
      addMaterialRow('button', btnItem.id, totalButtons, 'pieces', `${buttonsPerGarment} buttons per garment (${totalUnits} pieces)`);
    }
  }

  // 3. Shirt Collar Canvas
  if (uCat.includes('Full Sleeve') || uCat.includes('Half Sleeve') || uCat.includes('Set') || (uCat.includes('Shirt') && !uCat.includes('Trouser'))) {
    const collarCanvasItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('collar canvas') || m.sku.includes('COLLAR') || m.material_name.toLowerCase().includes('fusing'));
    if (collarCanvasItem) {
      addMaterialRow('other', collarCanvasItem.id, totalUnits, 'pieces', `1 pre-cut collar canvas piece per shirt (${totalUnits} pcs)`);
    }
  }

  // 4. Pant Waist Canvas, Zips & Hooks
  if (uCat.includes('Trouser') || uCat.includes('Pant') || uCat.includes('Set')) {
    const waistCanvasItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('waist canvas') || m.sku.includes('WST'));
    if (waistCanvasItem) {
      addMaterialRow('other', waistCanvasItem.id, totalUnits, 'meters', `1 meter waistband canvas roll per trouser (${totalUnits} meters)`);
    }

    const zipItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('zip') || m.sku.includes('ZIP'));
    if (zipItem) {
      addMaterialRow('zipper', zipItem.id, totalUnits, 'pieces', `1 pant metal zip per trouser (${totalUnits} pcs)`);
    }

    const hookItem = ALL_RAW_MATERIALS.find(m => m.material_name.toLowerCase().includes('hook') || m.sku.includes('HOOK'));
    if (hookItem) {
      addMaterialRow('hook', hookItem.id, totalUnits, 'sets', `1 waist hook set per trouser (${totalUnits} sets)`);
    }
  }

  // Scroll to materials section smoothly
  const table = document.getElementById('consumedItemsTable');
  if (table) {
    table.scrollIntoView({ behavior: 'smooth' });
  }

  if (typeof showToast === 'function') {
    showToast(`Calculated all raw materials & trims for ${totalUnits} uniforms!`, 'success');
  }

  calcVarianceReconciliation();
}

// ── Dynamic Material Rows ───────────────────────────────────────────────────
function addMaterialRow(role = 'fabric', preselectId = '', defaultQty = '', defaultUnit = 'meters', notes = '') {
  const placeholder = document.getElementById('materialEmptyPlaceholder');
  if (placeholder) placeholder.remove();

  matRowIdx++;
  const container = document.getElementById('materialRowsContainer');

  let optionsHtml = '<option value="">Select Material from Stock...</option>';
  ALL_RAW_MATERIALS.forEach(m => {
    const isSel = (preselectId && String(m.id) === String(preselectId)) ? ' selected' : '';
    optionsHtml += `<option value="${m.id}" data-stock="${m.current_stock}" data-unit="${m.unit}" ${isSel}>
      ${m.material_name} (${m.sku}) — Stock: ${m.current_stock} ${m.unit}
    </option>`;
  });

  const tr = document.createElement('tr');
  tr.id = 'mat-row-' + matRowIdx;
  tr.innerHTML = `
    <td>
      <select name="items[${matRowIdx}][material_role]" class="form-select form-select-sm" style="font-weight:600" onchange="calcVarianceReconciliation()">
        <option value="fabric" ${role === 'fabric' ? 'selected' : ''}>Cloth / Fabric (Meters)</option>
        <option value="button" ${role === 'button' ? 'selected' : ''}>Buttons (Pieces)</option>
        <option value="zipper" ${role === 'zipper' ? 'selected' : ''}>Zipper (Pieces)</option>
        <option value="hook" ${role === 'hook' ? 'selected' : ''}>Waist Hook (Sets)</option>
        <option value="other" ${role === 'other' ? 'selected' : ''}>Other / Canvas / Trims</option>
      </select>
    </td>
    <td>
      <select name="items[${matRowIdx}][variant_id]" class="form-select form-select-sm" onchange="onMaterialSelected(${matRowIdx}, this)" required>
        ${optionsHtml}
      </select>
      <div id="stock-hint-${matRowIdx}" style="font-size:0.75rem;color:#059669;margin-top:3px;font-weight:600"></div>
    </td>
    <td>
      <input type="number" name="items[${matRowIdx}][qty_used]" id="qty-input-${matRowIdx}" class="form-control form-control-sm text-center consumed-qty-input"
             step="0.01" min="0.01" required placeholder="0.00" value="${defaultQty}" oninput="checkStockLimit(${matRowIdx}); calcVarianceReconciliation();" style="font-weight:700">
    </td>
    <td>
      <input type="text" name="items[${matRowIdx}][unit]" id="unit-input-${matRowIdx}" class="form-control form-control-sm"
             value="${defaultUnit}" placeholder="meters/pcs">
      <input type="hidden" name="items[${matRowIdx}][notes]" value="${escapeHtml(notes)}">
    </td>
    <td class="text-center">
      <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeMaterialRow(${matRowIdx})" title="Remove">
        <i class="fas fa-trash"></i>
      </button>
    </td>
  `;

  container.appendChild(tr);

  // Trigger stock hint if preselected
  const sel = tr.querySelector(`select[name="items[${matRowIdx}][variant_id]"]`);
  if (sel && sel.value) {
    onMaterialSelected(matRowIdx, sel);
  }

  calcVarianceReconciliation();
}

function onMaterialSelected(idx, selectEl) {
  const opt = selectEl.options[selectEl.selectedIndex];
  const hint = document.getElementById('stock-hint-' + idx);
  const unitInp = document.getElementById('unit-input-' + idx);
  if (!opt || !opt.value) {
    if (hint) hint.textContent = '';
    return;
  }
  const stock = parseFloat(opt.getAttribute('data-stock')) || 0;
  const unit = opt.getAttribute('data-unit') || 'meters';
  const qtyInp = document.getElementById('qty-input-' + idx);
  const qty = parseFloat(qtyInp?.value) || 0;

  if (stock < qty && qty > 0) {
    if (hint) hint.innerHTML = `<span style="color:#dc2626"><i class="fas fa-exclamation-triangle"></i> Short stock! Available: ${stock} ${unit}</span>`;
  } else {
    if (hint) hint.textContent = `Available Stock: ${stock} ${unit}`;
  }

  if (unitInp && (!unitInp.value || unitInp.value === 'meters')) {
    unitInp.value = unit;
  }

  calcVarianceReconciliation();
}

function checkStockLimit(idx) {
  const sel = document.querySelector(`select[name="items[${idx}][variant_id]"]`);
  if (sel && sel.value) {
    onMaterialSelected(idx, sel);
  }
}

function removeMaterialRow(idx) {
  const el = document.getElementById('mat-row-' + idx);
  if (el) el.remove();
  const container = document.getElementById('materialRowsContainer');
  if (container && container.querySelectorAll('tr').length === 0) {
    container.innerHTML = `
      <tr id="materialEmptyPlaceholder">
        <td colspan="5" class="text-center text-muted py-4" style="font-size:0.85rem">
          <i class="fas fa-info-circle mr-1"></i> No materials added yet. Click <strong>'Add Another Material / Trim'</strong> or use <strong>'⚡ Auto-Calculate Required Trims'</strong> above.
        </td>
      </tr>
    `;
  }
  calcVarianceReconciliation();
}

// ── Streamlined Boutique Yield Variance & Trims Reconciliation Engine ──────
let currentFabricVarId = null;
let currentFabricDiff = 0.0;
let currentFabricDisp = 'returned_to_stock';
let currentFabricReason = '🧵 Stitching Damage / Machine Jam';

function selectFabricDisposition(disp) {
  currentFabricDisp = disp;
  ['returned_to_stock', 'scrapped', 'split'].forEach(d => {
    const card = document.getElementById(`cardOpt${d === 'returned_to_stock' ? 'Returned' : (d === 'scrapped' ? 'Scrapped' : 'Split')}`);
    if (card) {
      card.classList.toggle('active', d === disp);
      const radio = card.querySelector('input[type="radio"]');
      if (radio) radio.checked = (d === disp);
    }
  });

  const detailsBox = document.getElementById('fabricWastageDetailsBox');
  const splitRow = document.getElementById('fabricSplitInputsRow');
  const retInp = document.getElementById('fabricReturnedMetersInp');
  const wstInp = document.getElementById('fabricWastedMetersInp');

  if (disp === 'returned_to_stock') {
    if (detailsBox) detailsBox.style.display = 'none';
    if (splitRow) splitRow.style.display = 'none';
    if (retInp) retInp.value = currentFabricDiff.toFixed(2);
    if (wstInp) wstInp.value = '0.00';
  } else if (disp === 'scrapped') {
    if (detailsBox) detailsBox.style.display = 'block';
    if (splitRow) splitRow.style.display = 'none';
    if (retInp) retInp.value = '0.00';
    if (wstInp) wstInp.value = currentFabricDiff.toFixed(2);
  } else if (disp === 'split') {
    if (detailsBox) detailsBox.style.display = 'block';
    if (splitRow) splitRow.style.display = 'block';
    if (retInp && parseFloat(retInp.value) === 0 && wstInp && parseFloat(wstInp.value) === 0) {
      wstInp.value = currentFabricDiff.toFixed(2);
      retInp.value = '0.00';
    }
  }
  syncReconHiddenInputs();
}

function setFabricReason(reason, el) {
  currentFabricReason = reason;
  if (el && el.parentElement) {
    el.parentElement.querySelectorAll('.mat-pill').forEach(p => p.classList.remove('active'));
    el.classList.add('active');
  }
  syncReconHiddenInputs();
}

function onFabricSplitChange() {
  syncReconHiddenInputs();
}

function onTrimDamageInput(vid, surplus) {
  const wstInp = document.getElementById(`trimWastedInp_${vid}`);
  const wst = Math.min(surplus, Math.max(0, parseFloat(wstInp?.value) || 0));
  const ret = Math.max(0, surplus - wst);
  const statusEl = document.getElementById(`trimStatusBadge_${vid}`);

  if (statusEl) {
    if (wst > 0) {
      statusEl.innerHTML = `
        <span style="color:#b91c1c;font-weight:700"><i class="fas fa-trash-alt text-xs"></i> ${wst} broken/scrapped</span>
        <span class="mx-1">·</span>
        <span style="color:#047857;font-weight:700"><i class="fas fa-undo text-xs"></i> ${ret} returned</span>
      `;
    } else {
      statusEl.innerHTML = `<span style="color:#047857;font-weight:700"><i class="fas fa-check text-xs"></i> All ${surplus} Returned to Drawer</span>`;
    }
  }
  syncReconHiddenInputs();
}

let activeReconItems = [];

function calcVarianceReconciliation() {
  const card = document.getElementById('yieldReconciliationCard');
  if (!card) return;

  const totalUnits = parseInt(document.getElementById('formUnitsProduced')?.value, 10) || 0;
  const clothNeeded = parseFloat(document.getElementById('totalSizeClothDisplay')?.textContent) || 0;
  const uCat = (document.getElementById('formUniformCategory')?.value || document.getElementById('formGarmentType')?.value || '').toLowerCase();

  const matRows = document.querySelectorAll('#materialRowsContainer tr:not(#materialEmptyPlaceholder)');
  if (totalUnits <= 0 || matRows.length === 0) {
    card.style.display = 'none';
    return;
  }

  activeReconItems = [];
  let fabricAllocated = 0.0;
  let primaryFabVid = null;
  let primaryFabName = '';

  matRows.forEach(tr => {
    const roleSel = tr.querySelector('select[name*="[material_role]"]');
    const varSel = tr.querySelector('select[name*="[variant_id]"]');
    const qtyInp = tr.querySelector('.consumed-qty-input');
    const unitInp = tr.querySelector('input[name*="[unit]"]');

    const vId = varSel ? parseInt(varSel.value, 10) : 0;
    const role = roleSel ? roleSel.value : 'other';
    const allocQty = parseFloat(qtyInp?.value) || 0;
    const unit = unitInp ? unitInp.value : 'units';

    if (!vId || allocQty <= 0) return;

    const matObj = ALL_RAW_MATERIALS.find(m => String(m.id) === String(vId));
    const matName = matObj ? matObj.material_name : (varSel.options[varSel.selectedIndex]?.text || 'Material');

    let stdNeeded = allocQty;

    if (role === 'fabric') {
      fabricAllocated += allocQty;
      if (!primaryFabVid) {
        primaryFabVid = vId;
        primaryFabName = matName;
      }
      stdNeeded = clothNeeded > 0 ? clothNeeded : (totalUnits * 1.70);
    } else if (role === 'button') {
      let btnRate = 10;
      if (uCat.includes('full sleeve')) btnRate = 11;
      else if (uCat.includes('half sleeve')) btnRate = 8;
      else if (uCat.includes('apron')) btnRate = 5;
      else if (uCat.includes('polo') || uCat.includes('t-shirt') || uCat.includes('tshirt')) btnRate = 3;
      else if (uCat.includes('trouser') || uCat.includes('pant')) btnRate = 0;
      stdNeeded = totalUnits * btnRate;
    } else if (role === 'zipper' || role === 'hook') {
      stdNeeded = totalUnits * 1;
    } else {
      const mLow = matName.toLowerCase();
      if (mLow.includes('canvas') || mLow.includes('interlining') || mLow.includes('collar') || mLow.includes('waist')) {
        stdNeeded = totalUnits * 1;
      } else {
        stdNeeded = allocQty;
      }
    }

    stdNeeded = Math.round(stdNeeded * 100) / 100;
    const diff = Math.round((allocQty - stdNeeded) * 100) / 100;

    activeReconItems.push({
      variantId: vId,
      role: role,
      name: matName,
      unit: unit,
      allocated: allocQty,
      stdNeeded: stdNeeded,
      diff: diff
    });
  });

  if (activeReconItems.length === 0) {
    card.style.display = 'none';
    return;
  }

  card.style.display = 'block';

  // Average cloth norm per garment
  const avgNorm = totalUnits > 0 ? (clothNeeded / totalUnits) : 1.70;
  const theoreticalUnits = avgNorm > 0 ? Math.floor(fabricAllocated / avgNorm) : totalUnits;
  const fabricDiff = Math.round((fabricAllocated - clothNeeded) * 100) / 100;
  const missingGarments = theoreticalUnits > totalUnits ? (theoreticalUnits - totalUnits) : 0;

  currentFabricVarId = primaryFabVid;
  currentFabricDiff = Math.max(0, fabricDiff);

  // Update top summary bar
  document.getElementById('reconAllocatedDisplay').textContent = fabricAllocated.toFixed(2) + ' m';
  document.getElementById('reconAllocatedHint').textContent = `~${theoreticalUnits} uniforms possible at standard norm`;
  document.getElementById('reconActualDisplay').textContent = totalUnits + ' pcs';
  document.getElementById('reconActualNeededHint').textContent = `Requires ${clothNeeded.toFixed(2)} m cloth`;
  document.getElementById('reconVarianceDisplay').textContent = (fabricDiff >= 0 ? '+' : '') + fabricDiff.toFixed(2) + ' m';
  document.getElementById('reconVarianceGarmentsHint').textContent = missingGarments > 0 ? `~${missingGarments} uniforms worth of cloth difference` : 'Standard cutting yield';
  document.getElementById('reconTheoreticalUnitsInput').value = theoreticalUnits;

  // Fabric box prompt
  const fabricPrompt = document.getElementById('reconFabricQuestionText');
  if (fabricPrompt) {
    fabricPrompt.textContent = fabricDiff > 0 ? `Where did the remaining ${fabricDiff.toFixed(2)} meters of cloth go?` : `Fabric cutting conforms to standard yield (${fabricAllocated.toFixed(2)}m used).`;
  }

  // Populate Trims Table
  const trimsSection = document.getElementById('reconTrimsSection');
  const trimsTbody = document.getElementById('reconTrimsTableBody');
  const trimItems = activeReconItems.filter(it => it.role !== 'fabric');

  if (trimItems.length > 0 && trimsSection && trimsTbody) {
    trimsSection.style.display = 'block';
    trimsTbody.innerHTML = '';

    trimItems.forEach(it => {
      const vid = it.variantId;
      const surplus = Math.max(0, it.diff);
      const isSurplus = surplus > 0;

      let roleIcon = 'fas fa-box';
      if (it.role === 'button') roleIcon = 'fas fa-circle';
      else if (it.role === 'zipper') roleIcon = 'fas fa-barcode';
      else if (it.role === 'hook') roleIcon = 'fas fa-link';
      else if (it.name.toLowerCase().includes('canvas')) roleIcon = 'fas fa-layer-group';

      const tr = document.createElement('tr');
      tr.style.background = '#ffffff';
      tr.innerHTML = `
        <td style="font-weight:700;color:#0f172a;vertical-align:middle">
          <i class="${roleIcon} text-muted mr-1" style="font-size:0.8rem"></i> ${escapeHtml(it.name)}
        </td>
        <td style="vertical-align:middle;color:#475569">
          <strong>${it.allocated}</strong> issued · <strong>${it.stdNeeded}</strong> needed
        </td>
        <td style="vertical-align:middle">
          ${isSurplus ? `<span class="badge" style="background:#fffbeb;color:#b45309;border:1px solid #fde68a;font-weight:700">+${surplus} ${it.unit}</span>` : `<span class="badge badge-light">0 variance</span>`}
        </td>
        <td style="vertical-align:middle">
          ${isSurplus ? `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap">
              <span id="trimStatusBadge_${vid}" style="font-size:0.78rem">
                <span style="color:#047857;font-weight:700"><i class="fas fa-check text-xs"></i> All ${surplus} Returned to Drawer</span>
              </span>
              <div style="display:flex;align-items:center;gap:4px">
                <span style="font-size:0.72rem;color:#b91c1c;font-weight:600">Broken:</span>
                <input type="number" step="1" min="0" max="${surplus}" id="trimWastedInp_${vid}" class="form-control form-control-sm text-center" value="0" placeholder="0" style="width:65px;font-weight:700;padding:2px 4px;font-size:0.8rem" oninput="onTrimDamageInput(${vid}, ${surplus})">
              </div>
            </div>
          ` : `<span class="text-success text-xs font-weight-bold">✓ Standard Usage</span>`}
        </td>
      `;
      trimsTbody.appendChild(tr);
    });
  } else if (trimsSection) {
    trimsSection.style.display = 'none';
  }

  syncReconHiddenInputs();
}

function syncReconHiddenInputs() {
  const container = document.getElementById('reconHiddenInputsContainer');
  if (!container) return;
  container.innerHTML = '';

  activeReconItems.forEach(it => {
    const vid = it.variantId;
    let disp = 'returned_to_stock';
    let wasted = 0.0;
    let returned = Math.max(0, it.diff);
    let reason = 'Standard Usage';
    let notes = '';

    if (it.role === 'fabric') {
      disp = currentFabricDisp;
      if (disp === 'returned_to_stock') {
        wasted = 0.0;
        returned = currentFabricDiff;
        reason = 'Leftover Uncut Fabric Returned to Shelf';
      } else if (disp === 'scrapped') {
        wasted = currentFabricDiff;
        returned = 0.0;
        reason = currentFabricReason;
      } else if (disp === 'split') {
        returned = parseFloat(document.getElementById('fabricReturnedMetersInp')?.value) || 0;
        wasted = parseFloat(document.getElementById('fabricWastedMetersInp')?.value) || 0;
        reason = currentFabricReason;
      }
      notes = document.getElementById('fabricNotesInp')?.value || '';
    } else {
      // Trim item
      const wstInp = document.getElementById(`trimWastedInp_${vid}`);
      const wstVal = parseFloat(wstInp?.value) || 0;
      if (wstVal > 0) {
        disp = (wstVal >= it.diff) ? 'scrapped' : 'split';
        wasted = wstVal;
        returned = Math.max(0, it.diff - wstVal);
        reason = it.role === 'button' ? '🔘 Button Press Shatter / Crack' : (it.name.toLowerCase().includes('canvas') ? '🔥 Heat Fusing Bubble / Scorch' : 'Workshop Scrap / Spoilage');
        notes = `${wstVal} ${it.unit} damaged during tailoring`;
      } else {
        disp = 'returned_to_stock';
        wasted = 0.0;
        returned = Math.max(0, it.diff);
        reason = `Leftover Unused ${it.role} Returned to Store`;
      }
    }

    container.innerHTML += `
      <input type="hidden" name="recon[${vid}][variant_id]" value="${vid}">
      <input type="hidden" name="recon[${vid}][material_role]" value="${it.role}">
      <input type="hidden" name="recon[${vid}][material_name]" value="${escapeHtml(it.name)}">
      <input type="hidden" name="recon[${vid}][allocated_qty]" value="${it.allocated}">
      <input type="hidden" name="recon[${vid}][standard_needed_qty]" value="${it.stdNeeded}">
      <input type="hidden" name="recon[${vid}][unit]" value="${it.unit}">
      <input type="hidden" name="recon[${vid}][disposition]" value="${disp}">
      <input type="hidden" name="recon[${vid}][wasted_qty]" value="${wasted.toFixed(2)}">
      <input type="hidden" name="recon[${vid}][returned_qty]" value="${returned.toFixed(2)}">
      <input type="hidden" name="recon[${vid}][reason]" value="${escapeHtml(reason)}">
      <input type="hidden" name="recon[${vid}][notes]" value="${escapeHtml(notes)}">
    `;
  });
}

function escapeHtml(str) {
  if (!str) return '';
  const d = document.createElement('div');
  d.textContent = str;
  return d.innerHTML;
}

// ── Estimator Bridge & Initial Load ─────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
  const urlParams = new URLSearchParams(window.location.search);
  const fromEstimator = urlParams.get('from') === 'estimator';
  let appliedRun = null;

  if (fromEstimator) {
    try {
      appliedRun = JSON.parse(sessionStorage.getItem('fk_estimator_run'));
    } catch(e) {}
  }

  if (appliedRun && appliedRun.materials && appliedRun.materials.length > 0) {
    // Fill Uniform Category
    const uCatSelect = document.getElementById('formUniformCategory');
    const gTypeInput = document.getElementById('formGarmentType');

    if (appliedRun.garment === 'full_shirt') {
      if (uCatSelect) uCatSelect.value = 'Security Guard Uniform (Full Sleeve Shirt)';
      if (gTypeInput) gTypeInput.value = 'Security Guard Full Sleeve Shirt';
    } else if (appliedRun.garment === 'half_shirt') {
      if (uCatSelect) uCatSelect.value = 'Security Guard Uniform (Half Sleeve Shirt)';
      if (gTypeInput) gTypeInput.value = 'Security Guard Half Sleeve Shirt';
    } else if (appliedRun.garment === 'trouser') {
      if (uCatSelect) uCatSelect.value = 'Security Guard Trouser / Pant';
      if (gTypeInput) gTypeInput.value = 'Security Guard Trouser';
    } else if (appliedRun.garment === 'apron') {
      if (uCatSelect) uCatSelect.value = 'Doctor / Hospital Apron';
      if (gTypeInput) gTypeInput.value = 'Doctor / Hospital Apron';
    }

    const estPcs = appliedRun.feasiblePcs > 0 ? appliedRun.feasiblePcs : 10;
    const estMeter = appliedRun.meterPerPc > 0 ? appliedRun.meterPerPc : 1.70;
    
    // Extract size label e.g. "Size 40 (M)" -> "40 (M)"
    let szLabel = '40 (M)';
    if (appliedRun.sizeLabel) {
      const match = appliedRun.sizeLabel.match(/(\d+\s*\([A-Z]+\))/i);
      if (match) szLabel = match[1];
    }

    addSizeRow(szLabel, estPcs, estMeter);

    // Populate materials from estimator
    const container = document.getElementById('materialRowsContainer');
    if (container) container.innerHTML = '';
    matRowIdx = 0;

    appliedRun.materials.forEach(m => {
      if (m.id === 'manual_fabric') return;
      const isFabric = (m.unit || '').toLowerCase().includes('meter');
      let role = 'other';
      if (isFabric) role = 'fabric';
      else if ((m.name || '').toLowerCase().includes('button')) role = 'button';
      else if ((m.name || '').toLowerCase().includes('zip')) role = 'zipper';
      else if ((m.name || '').toLowerCase().includes('hook')) role = 'hook';

      const qty = m.allocatedQty || m.stock || 1;
      addMaterialRow(role, m.id, qty, m.unit || (isFabric ? 'meters' : 'pieces'), `Imported from Estimator run`);
    });

    sessionStorage.removeItem('fk_estimator_run');
    if (typeof showToast === 'function') {
      showToast('Loaded estimation parameters and materials into Production form!', 'success');
    }
  }
});
</script>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
