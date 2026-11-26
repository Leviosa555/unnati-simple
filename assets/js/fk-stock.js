/**
 * Fashion Kingdom: Stock List JavaScript
 */
function viewMaterialPhoto(url, name, details) {
  const modal = document.getElementById('imageViewerModal');
  if (!modal) return;
  document.getElementById('modalPreviewImage').src = url;
  document.getElementById('modalImageTitle').textContent = name;
  document.getElementById('modalImageSubtitle').textContent = details || '';
  modal.classList.add('open');
}

function openUploadPhotoModal(productId, productName, currentImgUrl) {
  const modal = document.getElementById('uploadPhotoModal');
  if (!modal) return;
  document.getElementById('uploadProdId').value = productId;
  document.getElementById('uploadProdName').textContent = productName;
  const currImg = document.getElementById('uploadCurrentThumb');
  if (currentImgUrl) {
    currImg.src = currentImgUrl;
    currImg.style.display = 'block';
  } else {
    currImg.style.display = 'none';
  }
  document.getElementById('materialPhotoInput').value = '';
  modal.classList.add('open');
}

function closeFKModal(modalId) {
  const modal = document.getElementById(modalId);
  if (modal) modal.classList.remove('open');
}

document.addEventListener('DOMContentLoaded', function() {
  // Close modals on escape key
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-overlay.open').forEach(m => m.classList.remove('open'));
    }
  });

  // Close modals on clicking overlay backdrop
  document.querySelectorAll('.modal-overlay').forEach(overlay => {
    overlay.addEventListener('click', function(e) {
      if (e.target === this) {
        this.classList.remove('open');
      }
    });
  });
});
