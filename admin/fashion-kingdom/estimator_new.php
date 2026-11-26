<?php
/**
 * Fashion Kingdom: Rough Production Yield Estimator
 * Visual calculator - pick materials and see production capacity
 */
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
requireAdmin();

$_SESSION['active_profile'] = 'fashion_kingdom';

// Fetch materials for estimator
$materials = db()->fetchAll("
    SELECT pv.id, pv.sku, pv.size, pv.current_stock,
           p.name AS product_name, p.brand, p.image,
           COALESCE(c.name, 'General') AS cat_name
    FROM product_variants pv
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE pv.status = 'active' AND p.status = 'active' AND p.item_type = 'material'
    ORDER BY (pv.current_stock > 0) DESC, p.name ASC
");

$pageTitle  = 'Production Yield Estimator';
$activePage = 'fk_estimator';
$breadcrumb = [
    ['label' => 'Fashion Kingdom', 'url' => APP_URL . '/admin/fashion-kingdom/index.php'],
    ['label' => 'Yield Estimator']
];

include dirname(dirname(__DIR__)) . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fashion-kingdom.css">

<style>
.estimator-grid { display:grid; grid-template-columns:560px 1fr; gap:24px; align-items:start; }
@media (max-width:991px) { .estimator-grid { grid-template-columns:1fr !important; } }
.swatch-tile { border:1px solid #e2e8f0; border-radius:8px; background:#fff; padding:6px 4px; text-align:center; cursor:pointer; transition:all 0.18s; position:relative; display:flex; flex-direction:column; align-items:center; min-height:94px; user-select:none; }
.swatch-tile:hover { border-color:#3b82f6; transform:translateY(-2px); box-shadow:0 4px 12px rgba(37,99,235,0.14); }
.swatch-tile.is-selected { border:2px solid #2563eb !important; background:#eff6ff !important; box-shadow:0 0 0 2px rgba(37,99,235,0.18) !important; }
.swatch-check { position:absolute; top:-5px; right:-5px; width:18px; height:18px; border-radius:50%; background:#2563eb; color:#fff; font-size:0.65rem; display:none; align-items:center; justify-content:center; box-shadow:0 2px 4px rgba(0,0,0,0.25); z-index:5; }
.swatch-tile.is-selected .swatch-check { display:flex; }
.swatch-name { font-size:0.72rem; font-weight:700; color:#1e293b; line-height:1.15; max-height:2.3em; overflow:hidden; width:100%; margin-bottom:3px; }
.swatch-stock { font-size:0.67rem; font-weight:700; padding:1px 5px; border-radius:10px; }
.swatch-stock.in-stock { background:#dcfce7; color:#15803d; border:1px solid #bbf7d0; }
#swatchGridList { display:grid; grid-template-columns:repeat(auto-fill, minmax(86px, 1fr)); gap:7px; max-height:255px; overflow-y:auto; padding:4px 2px; scrollbar-width:thin; scrollbar-color:#cbd5e1 transparent; }
#swatchGridList::-webkit-scrollbar { width:5px; }
#swatchGridList::-webkit-scrollbar-thumb { background:#cbd5e1; border-radius:4px; }
.yield-card { background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; transition:all 0.2s; cursor:pointer; }
.yield-card:hover { border-color:#3b82f6; transform:translateY(-1px); box-shadow:0 2px 8px rgba(37,99,235,0.1); }
.yield-card.active { border:2px solid #2563eb; background:#eff6ff; box-shadow:0 0 0 3px rgba(37,99,235,0.15); }
</style>

<!-- Page Header -->
<div class="fk-home-hero mb-4">
  <div class="d-flex justify-between align-center">
    <div>
      <h2><i class="fas fa-calculator mr-2"></i>Rough Production Yield Estimator</h2>
      <p>Select materials from stock to calculate live production capacity in real-time</p>
    </div>
    <a href="<?= APP_URL ?>/admin/fashion-kingdom/production.php" class="btn btn-primary">
      <i class="fas fa-arrow-down"></i> Apply to Production Form
    </a>
  </div>
</div>

<div class="estimator-grid">
  
  <!-- LEFT: Material Picker -->
  <div>
    <div class="card" style="border:2px solid #e2e8f0">
      <div class="card-header" style="background:#f8fafc;border-bottom:2px solid #e2e8f0">
        <div class="d-flex justify-between align-center mb-2">
          <strong style="font-size:0.95rem;color:#2563eb;font-weight:700">
            <i class="fas fa-box-open mr-1"></i> 1. PICK MATERIALS FROM STOCK (CLICK TO ADD):
          </strong>
          <input type="text" id="swatchSearch" class="form-control form-control-sm" placeholder="🔍 Search..." 
                 style="width:200px;border:1.5px solid #cbd5e1" oninput="filterSwatches()">
        </div>
        
        <!-- Filter Pills -->
        <div class="d-flex gap-1">
          <button type="button" class="btn btn-sm btn-primary filter-pill active" data-cat="all" onclick="filterCategory('all',this)">All</button>
          <button type="button" class="btn btn-sm btn-light filter-pill" data-cat="fabric" onclick="filterCategory('fabric',this)"><i class="fas fa-scroll"></i> Fabrics</button>
          <button type="button" class="btn btn-sm btn-light filter-pill" data-cat="button" onclick="filterCategory('button',this)"><i class="fas fa-dot-circle"></i> Buttons</button>
          <button type="button" class="btn btn-sm btn-light filter-pill" data-cat="canvas" onclick="filterCategory('canvas',this)"><i class="fas fa-layer-group"></i> Canvas</button>
          <button type="button" class="btn btn-sm btn-light filter-pill" data-cat="zip" onclick="filterCategory('zip',this)"><i class="fas fa-link"></i> Zips & Hooks</button>
        </div>
      </div>

      <div class="card-body" style="padding:14px">
        <div id="swatchGridList">
          <?php foreach ($materials as $m):
            $isFabric = (stripos($m['product_name'], 'Fabric') !== false || stripos($m['product_name'], 'Cloth') !== false || stripos($m['size'], 'Meter') !== false);
            $isButton = (stripos($m['product_name'], 'Button') !== false);
            $cat = $isFabric ? 'fabric' : ($isButton ? 'button' : 'canvas');
            $unit = $isFabric ? 'Meters' : 'Pcs';
            $inStock = $m['current_stock'] > 0;
          ?>
          <div class="swatch-tile" data-id="<?= $m['id'] ?>" data-cat="<?= $cat ?>" 
               data-name="<?= e($m['product_name']) ?>" data-stock="<?= $m['current_stock'] ?>" 
               data-unit="<?= $unit ?>" data-role="<?= $isFabric ? 'fabric' : 'trim' ?>"
               onclick="toggleSwatch(this)">
            <span class="swatch-check"><i class="fas fa-check"></i></span>
            <div style="font-size:1.2rem;color:<?= $isFabric ? '#3b82f6' : '#f59e0b' ?>">
              <i class="fas <?= $isFabric ? 'fa-scroll' : 'fa-dot-circle' ?>"></i>
            </div>
            <span class="swatch-name"><?= e($m['product_name']) ?></span>
            <span class="swatch-stock <?= $inStock ? 'in-stock' : 'out-of-stock' ?>">
              <?= number_format($m['current_stock']) ?> <?= $unit ?>
            </span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Selected Materials -->
    <div class="card mt-3" style="border:2px solid #e2e8f0">
      <div class="card-header" style="background:#eff6ff;border-bottom:2px solid #dbeafe">
        <div class="d-flex justify-between align-center">
          <strong style="font-size:0.9rem;color:#1e40af">
            <i class="fas fa-layer-group"></i> SELECTED MATERIALS:
          </strong>
          <span id="selectedCount" class="badge" style="background:#2563eb;color:#fff">0</span>
        </div>
      </div>
      <div class="card-body" style="min-height:120px" id="selectedList">
        <div class="text-center text-muted p-3">
          <i class="fas fa-hand-pointer" style="font-size:2rem;color:#cbd5e1;display:block;margin-bottom:8px"></i>
          No materials selected. Click swatches above.
        </div>
      </div>
    </div>
  </div>

  <!-- RIGHT: Yield Cards -->
  <div>
    <div class="card" style="border:2px solid #e2e8f0">
      <div class="card-header" style="background:#f0fdf4;border-bottom:2px solid #d1fae5">
        <strong style="font-size:1rem;color:#059669;font-weight:700">
          <i class="fas fa-chart-pie"></i> 2. TARGET GARMENT YIELD:
        </strong>
        <div style="font-size:0.8rem;color:#64748b;margin-top:4px">Size & Tailoring rule</div>
      </div>

      <div class="card-body" style="padding:20px">
        <!-- Garment Selector -->
        <div style="background:#fff;border:1px solid #cbd5e1;border-radius:10px;padding:14px;margin-bottom:16px">
          <div class="d-flex justify-between align-center mb-2">
            <span style="font-size:0.78rem;font-weight:700;color:#1e40af;text-transform:uppercase">
              <i class="fas fa-sliders-h"></i> Select Garment & Size:
            </span>
          </div>

          <div style="display:grid;grid-template-columns:1.2fr 1fr;gap:8px;margin-bottom:8px">
            <div>
              <label style="font-size:0.72rem;font-weight:700;color:#475569;margin-bottom:2px">Garment:</label>
              <select id="garmentType" class="form-select form-select-sm" onchange="recalc()">
                <option value="full_shirt">👔 Full Sleeve Shirt</option>
                <option value="half_shirt">👕 Half Sleeve Shirt</option>
                <option value="trouser">👖 Trousers / Pants</option>
                <option value="apron">🥼 Doctor Apron</option>
              </select>
            </div>
            <div>
              <label style="font-size:0.72rem;font-weight:700;color:#475569;margin-bottom:2px">Size:</label>
              <select id="garmentSize" class="form-select form-select-sm" onchange="recalc()">
                <option value="40">Size 40 (M)</option>
                <option value="38">Size 38 (S)</option>
                <option value="42">Size 42 (L)</option>
                <option value="44">Size 44 (XL)</option>
              </select>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:8px;align-items:end">
            <div>
              <label style="font-size:0.72rem;font-weight:700;color:#475569;margin-bottom:2px">Cloth/Pc:</label>
              <div class="d-flex align-center gap-1">
                <input type="number" id="clothPerPc" class="form-control form-control-sm text-center" 
                       step="0.05" value="1.70" oninput="recalc()" style="font-weight:700">
                <span style="font-size:0.78rem;color:#64748b;font-weight:600">m</span>
              </div>
            </div>
            <div>
              <label style="font-size:0.72rem;font-weight:700;color:#475569;margin-bottom:2px">Buttons/Pc:</label>
              <div class="d-flex align-center gap-1">
                <input type="number" id="buttonsPerPc" class="form-control form-control-sm text-center" 
                       value="11" oninput="recalc()" style="font-weight:700">
                <span style="font-size:0.78rem;color:#64748b;font-weight:600">btns</span>
              </div>
            </div>
            <button type="button" class="btn btn-sm btn-primary" onclick="recalc()" style="padding:0 12px;font-weight:700">
              <i class="fas fa-calculator"></i> Calculate
            </button>
          </div>
        </div>

        <!-- 4 Yield Cards Grid -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
          <!-- Full Sleeve -->
          <div class="yield-card" id="cardFull" onclick="selectCard('full_shirt')">
            <div class="d-flex justify-between align-center">
              <div style="font-weight:700;color:#1e293b;font-size:0.84rem">
                <i class="fas fa-tshirt text-primary"></i> Full Sleeve
              </div>
            </div>
            <div style="font-size:0.7rem;color:#64748b;margin-top:2px">1.7m + 11 btns</div>
            <div style="font-size:1.35rem;font-weight:800;color:#10b981;margin-top:3px" id="yieldFull">~0 pcs</div>
            <div style="font-size:0.72rem;color:#d97706;font-weight:600" id="btnsFull">0 btns</div>
          </div>

          <!-- Half Sleeve -->
          <div class="yield-card" id="cardHalf" onclick="selectCard('half_shirt')">
            <div class="d-flex justify-between align-center">
              <div style="font-weight:700;color:#1e293b;font-size:0.84rem">
                <i class="fas fa-tshirt" style="color:#0284c7"></i> Half Sleeve
              </div>
            </div>
            <div style="font-size:0.7rem;color:#64748b;margin-top:2px">1.4m + 8 btns</div>
            <div style="font-size:1.35rem;font-weight:800;color:#0284c7;margin-top:3px" id="yieldHalf">~0 pcs</div>
            <div style="font-size:0.72rem;color:#d97706;font-weight:600" id="btnsHalf">0 btns</div>
          </div>

          <!-- Trouser -->
          <div class="yield-card" id="cardTrouser" onclick="selectCard('trouser')">
            <div class="d-flex justify-between align-center">
              <div style="font-weight:700;color:#1e293b;font-size:0.84rem">
                <i class="fas fa-columns" style="color:#8b5cf6"></i> Trousers
              </div>
            </div>
            <div style="font-size:0.7rem;color:#64748b;margin-top:2px">1.25m + zip</div>
            <div style="font-size:1.35rem;font-weight:800;color:#8b5cf6;margin-top:3px" id="yieldTrouser">~0 pcs</div>
            <div style="font-size:0.72rem;color:#64748b;font-weight:600" id="trimsTrouser">0 zips</div>
          </div>

          <!-- Apron -->
          <div class="yield-card" id="cardApron" onclick="selectCard('apron')">
            <div class="d-flex justify-between align-center">
              <div style="font-weight:700;color:#1e293b;font-size:0.84rem">
                <i class="fas fa-user-md" style="color:#0d9488"></i> Aprons
              </div>
            </div>
            <div style="font-size:0.7rem;color:#64748b;margin-top:2px">2.0m + 5 btns</div>
            <div style="font-size:1.35rem;font-weight:800;color:#0d9488;margin-top:3px" id="yieldApron">~0 pcs</div>
            <div style="font-size:0.72rem;color:#d97706;font-weight:600" id="btnsApron">0 btns</div>
          </div>
        </div>

        <!-- Apply Button -->
        <button type="button" class="btn btn-primary mt-3" style="width:100%;font-weight:700;padding:10px" onclick="applyToForm()">
          <i class="fas fa-arrow-down"></i> Apply to Batch Order / Production Form
        </button>
      </div>
    </div>
  </div>

</div>

<script>
const MATERIALS = <?= json_encode($materials) ?>;
let selected = [];
let currentCat = 'all';

const SIZE_RATIOS = {
  full_shirt: { 38:1.55, 40:1.70, 42:1.85, 44:2.00 },
  half_shirt: { 38:1.30, 40:1.40, 42:1.50, 44:1.60 },
  trouser: { 38:1.20, 40:1.25, 42:1.30, 44:1.35 },
  apron: { 38:1.80, 40:2.00, 42:2.10, 44:2.20 }
};

function toggleSwatch(el) {
  const id = el.getAttribute('data-id');
  const idx = selected.findIndex(s => s.id == id);
  
  if (idx >= 0) {
    selected.splice(idx, 1);
    el.classList.remove('is-selected');
  } else {
    selected.push({
      id: id,
      name: el.getAttribute('data-name'),
      stock: parseFloat(el.getAttribute('data-stock')),
      unit: el.getAttribute('data-unit'),
      role: el.getAttribute('data-role')
    });
    el.classList.add('is-selected');
  }
  
  updateSelected();
  recalc();
}

function updateSelected() {
  const list = document.getElementById('selectedList');
  const count = document.getElementById('selectedCount');
  count.textContent = selected.length;
  
  if (selected.length === 0) {
    list.innerHTML = '<div class="text-center text-muted p-3"><i class="fas fa-hand-pointer" style="font-size:2rem;color:#cbd5e1;display:block;margin-bottom:8px"></i>No materials selected. Click swatches above.</div>';
    return;
  }
  
  let html = '';
  selected.forEach((m, i) => {
    const icon = m.role === 'fabric' ? 'fa-scroll' : 'fa-dot-circle';
    const color = m.role === 'fabric' ? '#2563eb' : '#f59e0b';
    html += `
      <div style="display:flex;align-items:center;gap:10px;padding:8px;border:1px solid #e2e8f0;border-radius:6px;margin-bottom:6px">
        <div style="width:32px;height:32px;border-radius:6px;background:#f8fafc;display:flex;align-items:center;justify-content:center;color:${color}">
          <i class="fas ${icon}"></i>
        </div>
        <div style="flex:1;min-width:0">
          <div style="font-weight:700;font-size:0.82rem;color:#1e293b">${m.name}</div>
          <div style="font-size:0.72rem;color:#15803d">Stock: ${m.stock.toLocaleString()} ${m.unit}</div>
        </div>
        <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeSelected(${i})" style="padding:3px 7px">
          <i class="fas fa-times"></i>
        </button>
      </div>
    `;
  });
  list.innerHTML = html;
}

function removeSelected(idx) {
  const m = selected[idx];
  selected.splice(idx, 1);
  document.querySelector(`[data-id="${m.id}"]`)?.classList.remove('is-selected');
  updateSelected();
  recalc();
}

function getFabricMeters() {
  return selected.filter(m => m.role === 'fabric').reduce((acc, m) => acc + m.stock, 0);
}

function recalc() {
  const fabric = getFabricMeters();
  const gType = document.getElementById('garmentType').value;
  const gSize = document.getElementById('garmentSize').value;
  const clothPer = parseFloat(document.getElementById('clothPerPc').value) || 1.70;
  const btnsPer = parseInt(document.getElementById('buttonsPerPc').value) || 11;
  
  // Auto-update cloth and buttons based on selection
  if (SIZE_RATIOS[gType] && SIZE_RATIOS[gType][gSize]) {
    document.getElementById('clothPerPc').value = SIZE_RATIOS[gType][gSize].toFixed(2);
  }
  if (gType === 'full_shirt') document.getElementById('buttonsPerPc').value = 11;
  if (gType === 'half_shirt') document.getElementById('buttonsPerPc').value = 8;
  if (gType === 'apron') document.getElementById('buttonsPerPc').value = 5;
  if (gType === 'trouser') document.getElementById('buttonsPerPc').value = 0;
  
  // Calculate yields
  const full = fabric > 0 ? Math.floor(fabric / 1.70) : 0;
  const half = fabric > 0 ? Math.floor(fabric / 1.40) : 0;
  const trs = fabric > 0 ? Math.floor(fabric / 1.25) : 0;
  const apr = fabric > 0 ? Math.floor(fabric / 2.00) : 0;
  
  document.getElementById('yieldFull').textContent = '~' + full + ' pcs';
  document.getElementById('yieldHalf').textContent = '~' + half + ' pcs';
  document.getElementById('yieldTrouser').textContent = '~' + trs + ' pcs';
  document.getElementById('yieldApron').textContent = '~' + apr + ' pcs';
  
  document.getElementById('btnsFull').textContent = (full * 11) + ' btns';
  document.getElementById('btnsHalf').textContent = (half * 8) + ' btns';
  document.getElementById('trimsTrouser').textContent = trs + ' zips';
  document.getElementById('btnsApron').textContent = (apr * 5) + ' btns';
}

function selectCard(type) {
  document.querySelectorAll('.yield-card').forEach(c => c.classList.remove('active'));
  document.getElementById('garmentType').value = type;
  recalc();
  
  const cardMap = { full_shirt:'cardFull', half_shirt:'cardHalf', trouser:'cardTrouser', apron:'cardApron' };
  document.getElementById(cardMap[type])?.classList.add('active');
}

function filterCategory(cat, btn) {
  currentCat = cat;
  document.querySelectorAll('.filter-pill').forEach(b => b.classList.remove('btn-primary', 'active'));
  document.querySelectorAll('.filter-pill').forEach(b => b.classList.add('btn-light'));
  btn.classList.remove('btn-light');
  btn.classList.add('btn-primary', 'active');
  applyFilters();
}

function filterSwatches() {
  applyFilters();
}

function applyFilters() {
  const search = document.getElementById('swatchSearch').value.toLowerCase();
  document.querySelectorAll('.swatch-tile').forEach(tile => {
    const cat = tile.getAttribute('data-cat');
    const name = tile.getAttribute('data-name').toLowerCase();
    const matchCat = currentCat === 'all' || cat === currentCat;
    const matchSearch = !search || name.includes(search);
    tile.style.display = (matchCat && matchSearch) ? 'flex' : 'none';
  });
}

function applyToForm() {
  if (typeof showToast === 'function') {
    showToast('Applied to production form!', 'success');
  }
  window.location.href = '<?= APP_URL ?>/admin/fashion-kingdom/production.php';
}

document.addEventListener('DOMContentLoaded', () => {
  recalc();
});
</script>

<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
