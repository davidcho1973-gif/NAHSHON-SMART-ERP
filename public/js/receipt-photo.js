(function (root) {
  'use strict';
  const results = new WeakMap();
  const PHOTO_EDGE = 2560, DOCUMENT_EDGE = 3840, MAX_EDGE = 8192;
  const DOCUMENT_NAME = /receipt|invoice|label|nameplate|serial|영수증|라벨|명판|송장|factura|recibo|etiqueta/i;

  function targetSize(width, height, mode) {
    const longest = Math.max(width, height), shortest = Math.min(width, height);
    // Long receipts need readable text across their short edge, not a 3840px
    // height limit which would turn an entire receipt into a narrow strip.
    const edge = mode === 'document'
      ? Math.min(MAX_EDGE, Math.max(DOCUMENT_EDGE, longest * Math.min(1, 1600 / shortest)))
      : PHOTO_EDGE;
    const scale = Math.min(1, edge / longest);
    return {width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale))};
  }

  // Detect repeated, aligned glyph-like components without reading their text.
  // This is a conservative quality hint, not OCR or semantic document recognition.
  // The caller supplies a thumbnail capped at 768px, bounding memory and CPU.
  function classifyPixels(image) {
    const {width, height, data} = image || {};
    if (!width || !height || width > 768 || height > 768 || !data || data.length !== width * height * 4) return 'unknown';
    const count = width * height, gray = new Uint8Array(count), integral = new Uint32Array((width + 1) * (height + 1));
    for (let y = 0; y < height; y++) {
      let row = 0;
      for (let x = 0; x < width; x++) {
        const i = y * width + x, p = i * 4;
        // Transparent pixels are displayed on white by the encoder as well.
        const alpha = data[p + 3] / 255;
        gray[i] = ((data[p] * .299 + data[p + 1] * .587 + data[p + 2] * .114) * alpha + 255 * (1 - alpha) + .5) | 0;
        row += gray[i]; integral[(y + 1) * (width + 1) + x + 1] = integral[y * (width + 1) + x + 1] + row;
      }
    }
    const mask = new Uint8Array(count), visited = new Uint8Array(count), stack = new Int32Array(count);
    for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) {
      const left = x > 10 ? x - 10 : 0, right = x + 11 < width ? x + 11 : width;
      const top = y > 10 ? y - 10 : 0, bottom = y + 11 < height ? y + 11 : height, stride = width + 1;
      const sum = integral[bottom * stride + right] - integral[top * stride + right] - integral[bottom * stride + left] + integral[top * stride + left];
      const mean = sum / ((right - left) * (bottom - top)), value = gray[y * width + x];
      mask[y * width + x] = value < mean - 35 ? 1 : value > mean + 45 ? 2 : 0;
    }
    const glyphs = [];
    for (let start = 0; start < count; start++) {
      if (!mask[start] || visited[start]) continue;
      let size = 0, used = 1, minX = width, maxX = 0, minY = height, maxY = 0;
      stack[0] = start; visited[start] = 1;
      while (used) {
        const i = stack[--used], x = i % width, y = (i / width) | 0;
        size++; if (x < minX) minX = x; if (x > maxX) maxX = x; if (y < minY) minY = y; if (y > maxY) maxY = y;
        let n;
        if (x && !visited[n = i - 1] && mask[n] === mask[start]) { visited[n] = 1; stack[used++] = n; }
        if (x + 1 < width && !visited[n = i + 1] && mask[n] === mask[start]) { visited[n] = 1; stack[used++] = n; }
        if (y && !visited[n = i - width] && mask[n] === mask[start]) { visited[n] = 1; stack[used++] = n; }
        if (y + 1 < height && !visited[n = i + width] && mask[n] === mask[start]) { visited[n] = 1; stack[used++] = n; }
      }
      const w = maxX - minX + 1, h = maxY - minY + 1, density = size / (w * h);
      if (size >= 6 && h >= 4 && h <= 48 && w >= 1 && w <= 64 && w / h <= 4 && density >= .12 && size <= 900) {
        glyphs.push({x:minX, y:minY, w, h, polarity:mask[start]});
        // Dense texture is ambiguous. Keep high quality instead of spending
        // unbounded time grouping thousands of possible characters on a phone.
        if (glyphs.length >= 2048) return 'unknown';
      }
    }
    for (const candidates of [glyphs, glyphs.map(g => ({x:g.y, y:g.x, w:g.h, h:g.w, polarity:g.polarity}))]) {
      const lines = [];
      candidates.sort((a, b) => a.y - b.y || a.x - b.x);
      for (const glyph of candidates) {
        const center = glyph.y + glyph.h / 2;
        let line = lines.find(row => row.polarity === glyph.polarity && Math.abs(row.center - center) <= Math.max(3, Math.min(row.height, glyph.h) * .35) && glyph.h / row.height >= .45 && glyph.h / row.height <= 2.2);
        if (!line) { line = {center, height:glyph.h, polarity:glyph.polarity, glyphs:[]}; lines.push(line); }
        line.glyphs.push(glyph);
      }
      let textLines = 0;
      for (const line of lines) {
        const sorted = line.glyphs.sort((a, b) => a.x - b.x);
        let run = 0, previous;
        for (const glyph of sorted) {
          run = previous && glyph.x - (previous.x + previous.w) <= Math.max(glyph.h, previous.h) * 3 ? run + 1 : 1;
          if (run >= 8) return 'document';
          if (run === 4) textLines++;
          previous = glyph;
        }
      }
      if (textLines >= 2) return 'document';
    }
    return 'standard';
  }

  function automaticMode(file, bitmap) {
    if (DOCUMENT_NAME.test(file.name || '')) return {mode:'document', reason:'document-name'};
    if (Math.max(bitmap.width, bitmap.height) / Math.min(bitmap.width, bitmap.height) >= 2.8) return {mode:'document', reason:'long-image'};
    const thumbnail = document.createElement('canvas');
    try {
      const scale = Math.min(1, 768 / Math.max(bitmap.width, bitmap.height));
      thumbnail.width = Math.max(1, Math.round(bitmap.width * scale)); thumbnail.height = Math.max(1, Math.round(bitmap.height * scale));
      const context = thumbnail.getContext('2d', {willReadFrequently:true});
      context.fillStyle = '#fff'; context.fillRect(0, 0, thumbnail.width, thumbnail.height);
      context.drawImage(bitmap, 0, 0, thumbnail.width, thumbnail.height);
      const mode = classifyPixels(context.getImageData(0, 0, thumbnail.width, thumbnail.height));
      return mode === 'unknown' ? {mode:'document', reason:'analysis-unavailable'} : {mode, reason:mode === 'document' ? 'text-like' : 'photo'};
    } catch (_) { return {mode:'document', reason:'analysis-unavailable'}; }
    finally { thumbnail.width = 1; thumbnail.height = 1; }
  }

  async function prepare(file, options = {}) {
    const requested = ['auto', 'standard', 'document', 'original'].includes(options.mode) ? options.mode : 'document';
    const keep = reason => {
      if (file && typeof file === 'object') results.set(file, {mode:'original', reason, width:null, height:null, quality:null, resized:false});
      return file;
    };
    if (requested === 'original') return keep('requested');
    if (!file || !/^image\/(jpeg|png|webp)$/.test(file.type)) return keep('unsupported-format');
    if (file.size <= 300 * 1024) return keep('already-small');
    if (!root.createImageBitmap) return keep('decoder-unavailable');
    let bitmap, canvas;
    try {
      bitmap = await root.createImageBitmap(file, {imageOrientation:'from-image'});
      if (!(bitmap.width > 0 && bitmap.height > 0)) return keep('invalid-dimensions');
      const profile = requested === 'auto' ? automaticMode(file, bitmap) : {mode:requested, reason:'selected'};
      const size = targetSize(bitmap.width, bitmap.height, profile.mode), quality = profile.mode === 'document' ? .94 : .90;
      // If the canvas height cap would make an unusually long receipt narrower
      // than its readable target, preserve the file instead of destroying text.
      if (profile.mode === 'document' && Math.min(size.width, size.height) < Math.min(1600, bitmap.width, bitmap.height)) {
        return keep('long-document-original');
      }
      canvas = document.createElement('canvas'); canvas.width = size.width; canvas.height = size.height;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
      if (!blob || blob.size >= file.size) return keep('no-saving');
      const output = new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', {type:'image/jpeg', lastModified:file.lastModified});
      results.set(output, {...profile, ...size, quality, resized:size.width !== bitmap.width || size.height !== bitmap.height});
      return output;
    } catch (_) { return keep('processing-failed'); }
    finally { if (bitmap) bitmap.close(); if (canvas) { canvas.width = 1; canvas.height = 1; } }
  }
  root.ReceiptPhoto = {prepare, getInfo:file => results.get(file) || null, targetSize, classifyPixels};
})(window);
