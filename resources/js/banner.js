// Banner pesan dijadikan JPEG maks. 1280 px sebelum diunggah. WebP/PNG diubah gateway WhatsApp menjadi PNG
// berukuran besar, sehingga pengirimannya lambat dan mudah habis waktu. Gagal diubah → file asli dipakai.
export async function shrinkBanner(input) {
    const file = input.files[0];
    if (!file) return null;
    try {
        const img = await createImageBitmap(file);
        const scale = Math.min(1, 1280 / Math.max(img.width, img.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff'; // JPEG tidak punya transparansi
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.85));
        if (!blob || (file.type === 'image/jpeg' && blob.size >= file.size)) return file;
        const small = new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
        const list = new DataTransfer();
        list.items.add(small);
        input.files = list.files;
        return small;
    } catch (e) {
        return file;
    }
}
