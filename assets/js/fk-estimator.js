/**
 * Fashion Kingdom: Standalone Production Yield Estimator
 */
const GARMENT_CONFIGS = {
  'Full Sleeve Shirt': { fabricNorm: 1.70, buttonNorm: 11, zipNorm: 0, hookNorm: 0, canvasNorm: 1, unit: 'shirt' },
  'Half Sleeve Shirt': { fabricNorm: 1.40, buttonNorm: 8,  zipNorm: 0, hookNorm: 0, canvasNorm: 1, unit: 'shirt' },
  'Trousers / Pants':  { fabricNorm: 1.25, buttonNorm: 0,  zipNorm: 1, hookNorm: 1, canvasNorm: 0, unit: 'pant' },
  'Doctor Apron / Coat': { fabricNorm: 2.00, buttonNorm: 5, zipNorm: 0, hookNorm: 0, canvasNorm: 0, unit: 'apron' }
};

let selectedEstimatorMaterials = {};

function initEstimator() {
  const searchInput = document.getElementById('swatchSearch');
  if (searchInput) {
    searchInput.addEventListener('input', function() {
      const q = this.value.toLowerCase().trim();
      document.querySelectorAll('.swatch-card').forEach(card => {
        const name = (card.getAttribute('data-name') || '').toLowerCase();
        const role = (card.getAttribute('data-role') || '').toLowerCase();
        card.style.display = (name.includes(q) || role.includes(q)) ? 'flex' : 'none';
      });
    });
  }

  // Filter pills
  document.querySelectorAll('.swatch-cat-pill').forEach(btn => {
    btn.addEventListener('click', function() {
      document.querySelectorAll('.swatch-cat-pill').forEach(b => b.classList.remove('active'));
      this.classList.add('active');
      const cat = this.getAttribute('data-cat');
      document.querySelectorAll('.swatch-card').forEach(card => {
        if (cat === 'all' || card.getAttribute('data-cat') === cat) {
          card.style.display = 'flex';
        } else {
          card.style.display = 'none';
        }
      });
    });
  });

  // Garment selector change
  const gSelect = document.getElementById('estimatorGarmentSelect');
  if (gSelect) {
    gSelect.addEventListener('change', updateEstimatorYield);
  }

  // Tooltip setup
  setupSwatchTooltips();
}

function toggleSwatch(element) {
  const id = element.getAttribute('data-id');
  const name = element.getAttribute('data-name');
  const role = element.getAttribute('data-role');
  const stock = parseFloat(element.getAttribute('data-stock') || '0');
  const unit = element.getAttribute('data-unit') || 'units';

  if (selectedEstimatorMaterials[id]) {
    delete selectedEstimatorMaterials[id];
    element.classList.remove('selected');
  } else {
    selectedEstimatorMaterials[id] = {
      id: id,
      name: name,
      role: role,
      stock: stock,
      inputQty: stock,
      unit: unit
    };
    element.classList.add('selected');
  }
  renderSelectedTray();
  updateEstimatorYield();
}

function renderSelectedTray() {
  const container = document.getElementById('selectedMaterialsTray');
  if (!container) return;

  const keys = Object.keys(selectedEstimatorMaterials);
  if (keys.length === 0) {
    container.innerHTML = '<div class="text-muted text-sm p-3 text-center">Click materials above to add them to this estimation run.</div>';
    return;
  }

  let html = '';
  keys.forEach(k => {
    const m = selectedEstimatorMaterials[k];
    html += `
      <div class="d-flex align-center justify-between p-2 mb-2 bg-light rounded" style="border:1px solid #e2e8f0">
        <div>
          <strong class="text-sm d-block text-dark">${escapeHtml(m.name)}</strong>
          <span class="text-xs text-muted">Stock: ${m.stock.toLocaleString()} ${m.unit}</span>
        </div>
        <div class="d-flex align-center gap-2">
          <input type="number" step="any" min="0" value="${m.inputQty}" 
                 class="form-control form-control-sm text-right" style="width:90px" 
                 onchange="updateMaterialQty('${m.id}', this.value)">
          <span class="text-xs text-muted">${m.unit}</span>
          <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeMaterial('${m.id}')">&times;</button>
        </div>
      </div>
    `;
  });
  container.innerHTML = html;
}

function updateMaterialQty(id, val) {
  if (selectedEstimatorMaterials[id]) {
    selectedEstimatorMaterials[id].inputQty = parseFloat(val) || 0;
    updateEstimatorYield();
  }
}

function removeMaterial(id) {
  const el = document.querySelector(`.swatch-card[data-id="${id}"]`);
  if (el) el.classList.remove('selected');
  delete selectedEstimatorMaterials[id];
  renderSelectedTray();
  updateEstimatorYield();
}

function updateEstimatorYield() {
  let totalFabric = 0;
  let totalButtons = 0;
  let totalZips = 0;
  let totalHooks = 0;
  let totalCanvas = 0;

  Object.values(selectedEstimatorMaterials).forEach(m => {
    const qty = m.inputQty;
    const r = m.role.toLowerCase();
    if (r.includes('fabric') || r.includes('cloth')) {
      totalFabric += qty;
    } else if (r.includes('button')) {
      totalButtons += qty;
    } else if (r.includes('zip')) {
      totalZips += qty;
    } else if (r.includes('hook')) {
      totalHooks += qty;
    } else if (r.includes('canvas')) {
      totalCanvas += qty;
    }
  });

  // Calculate yield for each standard garment
  renderGarmentResult('yieldFullShirt', 'Full Sleeve Shirt', totalFabric, totalButtons, totalZips, totalHooks, totalCanvas);
  renderGarmentResult('yieldHalfShirt', 'Half Sleeve Shirt', totalFabric, totalButtons, totalZips, totalHooks, totalCanvas);
  renderGarmentResult('yieldPants', 'Trousers / Pants', totalFabric, totalButtons, totalZips, totalHooks, totalCanvas);
  renderGarmentResult('yieldApron', 'Doctor Apron / Coat', totalFabric, totalButtons, totalZips, totalHooks, totalCanvas);
}

function renderGarmentResult(elemId, garmentName, fabric, buttons, zips, hooks, canvas) {
  const box = document.getElementById(elemId);
  if (!box) return;

  const cfg = GARMENT_CONFIGS[garmentName];
  if (!cfg) return;

  if (fabric <= 0) {
    box.querySelector('.yield-val').textContent = '~0 pcs';
    box.querySelector('.yield-detail').textContent = 'Add fabric/cloth above to calculate';
    box.querySelector('.yield-badge').className = 'badge badge-secondary yield-badge';
    box.querySelector('.yield-badge').textContent = 'Awaiting fabric';
    return;
  }

  const byFabric = Math.floor(fabric / cfg.fabricNorm);
  let maxPossible = byFabric;
  let bottleneck = 'Fabric';

  if (cfg.buttonNorm > 0 && buttons > 0) {
    const byBtn = Math.floor(buttons / cfg.buttonNorm);
    if (byBtn < maxPossible) {
      maxPossible = byBtn;
      bottleneck = 'Buttons';
    }
  }

  if (cfg.zipNorm > 0 && zips > 0) {
    if (zips < maxPossible) {
      maxPossible = Math.floor(zips / cfg.zipNorm);
      bottleneck = 'Zippers';
    }
  }

  box.querySelector('.yield-val').textContent = `~${maxPossible} ${cfg.unit}s`;
  box.querySelector('.yield-detail').textContent = `Based on ${fabric.toLocaleString()}m fabric (${cfg.fabricNorm}m/pc)`;
  const badge = box.querySelector('.yield-badge');
  if (maxPossible > 0) {
    badge.className = 'badge badge-success yield-badge';
    badge.textContent = `${maxPossible} pcs achievable`;
  } else {
    badge.className = 'badge badge-danger yield-badge';
    badge.textContent = `Limited by ${bottleneck}`;
  }
}

function setupSwatchTooltips() {
  const tooltip = document.getElementById('swatchGlobalTooltip');
  if (!tooltip) return;

  document.querySelectorAll('.swatch-card').forEach(card => {
    card.addEventListener('mouseenter', function(e) {
      const name = this.getAttribute('data-name');
      const stock = this.getAttribute('data-stock');
      const unit = this.getAttribute('data-unit');
      const role = this.getAttribute('data-role');
      const spec = this.getAttribute('data-spec') || '';

      tooltip.querySelector('.tt-title').textContent = name;
      tooltip.querySelector('.tt-badge').textContent = `Stock: ${parseFloat(stock).toLocaleString()} ${unit}`;
      tooltip.querySelector('.tt-detail').textContent = spec ? `${role} • ${spec}` : role;

      tooltip.style.display = 'block';
      positionTooltip(e);
    });

    card.addEventListener('mousemove', function(e) {
      positionTooltip(e);
    });

    card.addEventListener('mouseleave', function() {
      tooltip.style.display = 'none';
    });
  });

  function positionTooltip(e) {
    const offset = 14;
    let left = e.clientX + offset;
    let top = e.clientY + offset;
    const ttWidth = 250;
    const ttHeight = 100;

    if (left + ttWidth > window.innerWidth - 12) {
      left = e.clientX - ttWidth - offset;
    }
    if (top + ttHeight > window.innerHeight - 12) {
      top = e.clientY - ttHeight - offset;
    }
    tooltip.style.left = `${Math.max(12, left)}px`;
    tooltip.style.top = `${Math.max(12, top)}px`;
  }
}

function escapeHtml(str) {
  const d = document.createElement('div');
  d.textContent = str;
  return d.innerHTML;
}

document.addEventListener('DOMContentLoaded', initEstimator);
