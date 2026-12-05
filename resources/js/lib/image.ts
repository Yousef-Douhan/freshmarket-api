/**
 * يصغّر صورة الجوال قبل رفعها: أطول ضلع 1024px و JPEG بجودة 0.85.
 * صورة الكاميرا (4-8 MB) تصير عادة أقل من 300 KB، فترفع بسرعة وتبقى ضمن حد الخادم (4 MB).
 * إن تعذر التصغير (متصفح قديم أو صورة تالفة) تُرفع الصورة كما هي.
 */
export async function shrinkImage(file: File, maxSide = 1024, quality = 0.85): Promise<Blob> {
  try {
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const width = Math.round(bitmap.width * scale);
    const height = Math.round(bitmap.height * scale);

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) return file;
    ctx.fillStyle = '#ffffff'; // PNG شفاف يصير بخلفية بيضاء بدل السوداء في JPEG
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(bitmap, 0, 0, width, height);
    bitmap.close();

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
    return blob && blob.size < file.size ? blob : file;
  } catch {
    return file;
  }
}
