</main>

<div id="selfieModal" class="modal-backdrop" onclick="if(event.target===this) closeSelfieModal()">
    <div class="modal-content">
        <div class="modal-header">
            <h4 id="selfieModalTitle" class="modal-title">Preview Foto Selfie</h4>
            <button type="button" class="modal-close" onclick="closeSelfieModal()">&times;</button>
        </div>
        <div class="modal-body">
            <img id="selfieModalImg" src="" alt="Foto Selfie Absensi">
        </div>
    </div>
</div>

<footer class="site-footer">
    &copy; <?= date('Y') ?> Sistem Absensi Karyawan Cafe — Wajib Jadwal &amp; Verifikasi Foto Selfie
</footer>

<script>
function openSelfieModal(src, title) {
    var modal = document.getElementById('selfieModal');
    var img = document.getElementById('selfieModalImg');
    var heading = document.getElementById('selfieModalTitle');
    img.src = src;
    heading.textContent = title || 'Preview Foto Selfie';
    modal.classList.add('show');
}

function closeSelfieModal() {
    var modal = document.getElementById('selfieModal');
    var img = document.getElementById('selfieModalImg');
    modal.classList.remove('show');
    img.src = '';
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeSelfieModal();
    }
});
</script>
</body>
</html>
