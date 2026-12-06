import qrcode from 'qrcode-generator';

// QR di cetakan voucher: alamat cek sisa + kode, jadi pembeli cukup scan
document.querySelectorAll('[data-qr]').forEach((el) => {
    const qr = qrcode(0, 'M');
    qr.addData(el.dataset.qr);
    qr.make();
    el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 8, scalable: true });
});
document.body.dataset.qrReady = '1';
