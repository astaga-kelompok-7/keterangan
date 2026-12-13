(function(){
const $ = id => document.getElementById(id);
const toRupiah = n => 'Rp ' + Math.round(n).toLocaleString('id-ID');

// Dialog konfirmasi bawaan desain aplikasi, tanpa popup browser bertuliskan localhost.
const confirmDialog = $('tk-confirm-dialog');
const approvedForms = new WeakSet();
let pendingSubmit = null;
if (confirmDialog) {
    const cancelButton = $('tk-confirm-cancel');
    const yesButton = $('tk-confirm-yes');
    const closeDialog = () => {
        if (confirmDialog.open) confirmDialog.close();
        else confirmDialog.removeAttribute('open');
        pendingSubmit = null;
    };
    cancelButton?.addEventListener('click', closeDialog);
    confirmDialog.addEventListener('cancel', e => { e.preventDefault(); closeDialog(); });
    yesButton?.addEventListener('click', () => {
        const data = pendingSubmit;
        closeDialog();
        if (!data) return;
        approvedForms.add(data.form);
        if (typeof data.form.requestSubmit === 'function') {
            if (data.submitter) data.form.requestSubmit(data.submitter);
            else data.form.requestSubmit();
        } else {
            // Browser lama: pertahankan nama/value tombol aksi ketika perlu.
            if (data.submitter?.name) {
                const hidden = document.createElement('input');
                hidden.type = 'hidden'; hidden.name = data.submitter.name;
                hidden.value = data.submitter.value;
                data.form.appendChild(hidden);
            }
            data.form.submit();
        }
    });
    document.addEventListener('submit', ev => {
        const form = ev.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (approvedForms.has(form)) { approvedForms.delete(form); return; }
        const msg = ev.submitter?.dataset.confirm || form.dataset.confirmForm;
        if (!msg) return;
        ev.preventDefault();
        pendingSubmit = { form, submitter: ev.submitter || null };
        $('tk-confirm-message').textContent = msg;
        if (typeof confirmDialog.showModal === 'function') confirmDialog.showModal();
        else confirmDialog.setAttribute('open', '');
    }, true);
}

// Admin Product Form
const productForm = $('product-form');
if (productForm) {
    document.querySelectorAll('.edit-product').forEach(btn => btn.addEventListener('click', () => {
        const p = JSON.parse(btn.dataset.product);
        for (const f of ['id', 'name', 'description', 'price', 'stock', 'discount']) {
            const el = $('edit-' + f);
            if (el) el.value = p[f];
        }
        if ($('edit-active')) $('edit-active').checked = !!Number(p.active);
        productForm.scrollIntoView({ behavior: 'smooth' });
    }));
    $('product-reset')?.addEventListener('click', () => {
        if ($('edit-id')) $('edit-id').value = '';
        if ($('edit-active')) $('edit-active').checked = true;
    });
}

// Admin Finance Form (Cashflow Edit)
const financeForm = $('finance-form');
if (financeForm) {
    document.querySelectorAll('.btn-edit-cf').forEach(btn => btn.addEventListener('click', () => {
        const cf = JSON.parse(btn.dataset.json);
        $('fin-action').value = 'admin_cashflow_edit';
        $('fin-id').value = cf.id;
        $('fin-type').value = cf.type;
        $('fin-date').value = cf.date;
        $('fin-amount').value = cf.amount;
        $('fin-category').value = cf.category;
        $('fin-note').value = cf.note || '';
        $('finance-form-title').textContent = 'Edit Catatan Transaksi #' + cf.id;
        $('fin-submit').textContent = 'Simpan Perubahan ↗';
        if ($('fin-reset')) $('fin-reset').style.display = 'inline-block';
        financeForm.scrollIntoView({ behavior: 'smooth' });
    }));

    $('fin-reset')?.addEventListener('click', () => {
        financeForm.reset();
        $('fin-action').value = 'admin_cashflow_add';
        $('fin-id').value = '';
        $('finance-form-title').textContent = 'Catat Transaksi Harian';
        $('fin-submit').textContent = 'Simpan Transaksi ↗';
        $('fin-reset').style.display = 'none';
    });
}

// Midtrans Snap Sandbox: tombol pembayaran di halaman detail pesanan.
// Browser tidak pernah dipercaya untuk mengubah status menjadi lunas.
const midtransPanel = $('midtrans-payment');
if (midtransPanel) {
    const payButton = $('midtrans-pay-button');
    const checkButton = $('midtrans-check-button');
    const statusMessage = $('midtrans-message');
    const callPayment = async (action) => {
        const params = new URLSearchParams({
            action,
            csrf: midtransPanel.dataset.csrf,
            order_id: midtransPanel.dataset.orderId
        });
        const response = await fetch('index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'Accept': 'application/json' },
            body: params.toString()
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'Permintaan pembayaran gagal.');
        return data;
    };
    const syncAndRefresh = async () => {
        if (statusMessage) statusMessage.textContent = 'Memeriksa status terbaru ke server Midtrans...';
        try {
            await callPayment('midtrans_refresh');
            window.location.reload();
        } catch (err) {
            if (statusMessage) statusMessage.textContent = '⚠ ' + err.message;
        }
    };
    payButton?.addEventListener('click', async () => {
        payButton.disabled = true;
        if (statusMessage) statusMessage.textContent = 'Menghubungkan pesanan ke Midtrans Sandbox...';
        try {
            if (!window.snap || typeof window.snap.pay !== 'function') {
                throw new Error('Snap.js tidak termuat. Periksa internet dan Client Key Sandbox.');
            }
            const data = await callPayment('midtrans_start');
            if (statusMessage) statusMessage.textContent = 'Silakan selesaikan pembayaran pada jendela Midtrans.';
            window.snap.pay(data.token, {
                onSuccess: () => syncAndRefresh(),
                onPending: () => syncAndRefresh(),
                onError: () => syncAndRefresh(),
                onClose: () => {
                    if (statusMessage) statusMessage.textContent = 'Jendela pembayaran ditutup. Pembayaran belum tentu selesai; cek status bila sudah membayar.';
                }
            });
        } catch (err) {
            if (statusMessage) statusMessage.textContent = '⚠ ' + err.message;
        } finally {
            payButton.disabled = false;
        }
    });
    checkButton?.addEventListener('click', syncAndRefresh);
}

// Checkout Form & Maps
const checkout = $('checkout-form');
if (!checkout) return;

const district = $('district');
const village = $('village');

function recalc() {
    if (!district || !village) return;
    const isKamal = district.value.trim().toLowerCase() === 'kamal';
    const isTelang = /^(?:(?:desa|ds\.|kelurahan|kel\.)\s+)?telang$/i.test(village.value.trim());
    const isFree = isKamal && isTelang;
    const fee = isFree ? 0 : 8000;
    
    if ($('ship-display')) {
        $('ship-display').textContent = isFree ? 'Rp 0 (Gratis Ongkir Telang!)' : toRupiah(fee);
    }
    if ($('total-display') && window.CHECKOUT_DATA) {
        $('total-display').textContent = toRupiah(window.CHECKOUT_DATA.net + fee);
    }
    if ($('shipping-hint')) {
        if (isFree) {
            $('shipping-hint').innerHTML = '🚚 <span style="color:#0e8991;font-weight:700">🎉 Selamat! Pengiriman ke Desa Telang, Kec. Kamal mendapatkan GRATIS ONGKIR (Rp 0).</span>';
        } else {
            $('shipping-hint').innerHTML = '🚚 <strong>Ketentuan Ongkir:</strong> Gratis ongkir khusus <strong>Desa Telang, Kecamatan Kamal</strong>. Wilayah lain di Kab. Bangkalan Rp 8.000.';
        }
    }
}

if (district && village) {
    district.addEventListener('change', recalc);
    district.addEventListener('input', recalc);
    village.addEventListener('input', recalc);
    village.addEventListener('change', recalc);
    recalc(); // Run on init
}

const qris = $('qris-extra');
const radios = document.querySelectorAll('input[name=method]');
radios.forEach(r => r.addEventListener('change', () => {
    if (qris) {
        qris.hidden = document.querySelector('input[name=method]:checked').value !== 'qris';
    }
}));

if (typeof L === 'undefined' || !$('checkout-map')) {
    if ($('map-result')) $('map-result').textContent = 'Peta memerlukan koneksi internet. Silakan isi alamat secara manual.';
    return;
}

// Titik tengah adalah posisi awal tampilan (bukan alamat pelanggan/outlet).
const defaultLat = -7.061;
const defaultLng = 112.746;
const map = L.map('checkout-map').setView([defaultLat, defaultLng], 12);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    maxZoom: 19
}).addTo(map);

let marker = null;
let gpsAccuracyCircle = null;
let pinGeneration = 0;
// Batasi permintaan pencarian/geocoding berturut-turut pada satu browser.
// Untuk trafik besar, gunakan penyedia geocoding dengan kapasitas yang sesuai.
let geocodeQueue = Promise.resolve();
let lastGeocodeRequest = 0;
function geocodeFetch(url) {
    const next = geocodeQueue.then(async () => {
        const wait = Math.max(0, 1200 - (Date.now() - lastGeocodeRequest));
        if (wait) await new Promise(resolve => setTimeout(resolve, wait));
        lastGeocodeRequest = Date.now();
        return fetch(url, { headers: { 'Accept-Language': 'id' } });
    });
    geocodeQueue = next.then(() => undefined, () => undefined);
    return next;
}
function withinMapBounds(lat, lng) {
    return Number.isFinite(lat) && Number.isFinite(lng) &&
        lat >= -7.5 && lat <= -6.4 && lng >= 112.3 && lng <= 113.3;
}
function clearPin() {
    pinGeneration++;
    if (marker) { map.removeLayer(marker); marker = null; }
    if (gpsAccuracyCircle) { map.removeLayer(gpsAccuracyCircle); gpsAccuracyCircle = null; }
    $('latitude').value = '';
    $('longitude').value = '';
}

function pin(lat, lng, fly = true) {
    if (!withinMapBounds(lat, lng)) {
        if ($('map-result')) $('map-result').textContent = '⚠ Koordinat di luar rentang peta Bangkalan. Pilih alamat di Kabupaten Bangkalan.';
        return false;
    }
    pinGeneration++;
    if (gpsAccuracyCircle) { map.removeLayer(gpsAccuracyCircle); gpsAccuracyCircle = null; }
    if (marker) {
        marker.setLatLng([lat, lng]);
    } else {
        marker = L.marker([lat, lng], { draggable: true }).addTo(map);
        marker.on('dragend', () => {
            const p = marker.getLatLng();
            pin(p.lat, p.lng, false);
            reverse(p.lat, p.lng);
        });
    }
    $('latitude').value = lat.toFixed(7);
    $('longitude').value = lng.toFixed(7);
    if (fly) {
        map.flyTo([lat, lng], Math.max(map.getZoom(), 16));
    }
    return true;
}

async function reverse(lat, lng) {
    const expectedPin = pinGeneration;
    if ($('map-result')) $('map-result').textContent = 'Mencari detail alamat dari titik peta (' + lat.toFixed(5) + ', ' + lng.toFixed(5) + ')...';
    try {
        const r = await geocodeFetch('https://nominatim.openstreetmap.org/reverse?format=json&addressdetails=1&lat=' + lat + '&lon=' + lng + '&zoom=18');
        if (!r.ok) throw Error('Limit layanan peta geocoding');
        const d = await r.json();
        if (expectedPin !== pinGeneration) return;
        const a = d.address || {};
        const display = d.display_name || '';
        const inBangkalan = /bangkalan/i.test([a.county, a.city, a.state_district, display].join(' '));
        if (!inBangkalan) {
            clearPin();
            if ($('map-result')) $('map-result').textContent = '⚠ Geocoding menunjukkan lokasi di luar Kabupaten Bangkalan. Pilih titik lain.';
            return;
        }

        // Jangan cocokkan nama 'Bangkalan' dari county/hasil full address: ini
        // dahulu salah mengisi kecamatan Bangkalan meskipun lokasi sebenarnya Kamal.
        let found = '';
        const districtParts = [a.city_district, a.municipality, a.district, a.town, a.suburb].filter(Boolean);
        for (const option of district.options) {
            if (option.value && districtParts.some(part =>
                new RegExp('(?:^|\\W)' + option.value + '(?:$|\\W)', 'i').test(part)
            )) { found = option.value; break; }
        }
        if (found) district.value = found;
        const vill = a.village || a.hamlet || a.neighbourhood || '';
        if (vill) village.value = vill;
        // Nama lokasi dari geocoding tidak menggantikan patokan yang diketik pengguna.
        if ($('map-result')) {
            $('map-result').textContent = '✅ Koordinat terpilih: Lat ' + lat.toFixed(6) +
                ', Lng ' + lng.toFixed(6) + (vill ? ' · ' + vill : '') +
                (found ? ', ' + found : '') + '. Pastikan kecamatan, desa, dan alamat/RT-RW benar sebelum checkout.';
        }
        recalc();
    } catch (e) {
        if (expectedPin !== pinGeneration) return;
        if ($('map-result')) {
            $('map-result').textContent = '📍 Koordinat dipilih: Lat ' + lat.toFixed(6) + ', Lng ' + lng.toFixed(6) + '. Geocoding belum tersedia; silakan isi alamat lengkap dan patokan manual.';
        }
    }
}

map.on('click', e => {
    if (pin(e.latlng.lat, e.latlng.lng, true)) reverse(e.latlng.lat, e.latlng.lng);
});

$('map-search-btn')?.addEventListener('click', async () => {
    const query = $('map-search').value.trim();
    if (!query) return;
    if ($('map-result')) $('map-result').textContent = 'Mencari lokasi di Bangkalan...';
    try {
        const r = await geocodeFetch('https://nominatim.openstreetmap.org/search?format=json&addressdetails=1&limit=5&countrycodes=id&q=' + encodeURIComponent(query + ', Kabupaten Bangkalan, Jawa Timur, Indonesia'));
        if (!r.ok) throw Error('Layanan pencarian tidak merespon');
        const results = await r.json();
        const place = results.find(p => /bangkalan/i.test(p.display_name) && withinMapBounds(Number(p.lat), Number(p.lon)));
        if (!place) throw Error('Lokasi dalam Kabupaten Bangkalan tidak ditemukan. Coba alamat lebih spesifik');
        const lat = Number(place.lat), lng = Number(place.lon);
        if (pin(lat, lng, true)) await reverse(lat, lng);
    } catch (e) {
        if ($('map-result')) $('map-result').textContent = '⚠ ' + e.message + '. Anda masih dapat mengisi alamat secara manual.';
    }
});

$('map-gps-btn')?.addEventListener('click', () => {
    if (!navigator.geolocation) {
        if ($('map-result')) $('map-result').textContent = 'Browser ini tidak mendukung GPS. Silakan klik pada peta atau isi alamat manual.';
        return;
    }
    if ($('map-result')) $('map-result').textContent = 'Mendeteksi titik koordinat perangkat Anda...';
    navigator.geolocation.getCurrentPosition(
        pos => {
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;
            if (pin(lat, lng, true)) {
                reverse(lat, lng).then(() => {
                    if (!marker) return;
                    const accuracy = Math.round(pos.coords.accuracy);
                    gpsAccuracyCircle = L.circle([lat, lng], { radius: pos.coords.accuracy, color: '#0e8991', weight: 1, fillOpacity: 0.08 }).addTo(map);
                    if ($('map-result')) $('map-result').textContent += ' GPS memperkirakan akurasi ±' + accuracy + ' meter. Geser pin ke lokasi tujuan jika perlu.';
                });
            }
        },
        err => {
            if ($('map-result')) $('map-result').textContent = 'Gagal mendeteksi lokasi GPS: ' + err.message + '. Silakan klik langsung pada peta.';
        },
        { enableHighAccuracy: true, timeout: 10000 }
    );
});

})();
