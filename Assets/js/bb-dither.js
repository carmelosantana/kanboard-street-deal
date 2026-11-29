/* bb-dither.js — 1-bit dither for Beige Bullet print art. No dependencies. */
  const KERNELS = {
    atkinson: { div: 8, taps: [[1, 0, 1], [2, 0, 1], [-1, 1, 1], [0, 1, 1], [1, 1, 1], [0, 2, 1]] },
    floyd: { div: 16, taps: [[1, 0, 7], [-1, 1, 3], [0, 1, 5], [1, 1, 1]] }
  };
  const BAYER4 = [0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5];

  // opts: lo, hi (input levels 0..1), floor, ceil (output tone range, keeps shapes from vanishing to pure paper),
  //       invert (dots mark light instead of dark), mask (Uint8Array, 1 = inside), edge (ink the mask outline), algo
  function dither(rgba, w, h, o) {
    o = o || {};
    const lo = o.lo == null ? 0.03 : o.lo, hi = o.hi == null ? 0.8 : o.hi, fl = o.floor == null ? 0.04 : o.floor, cl = o.ceil == null ? 0.86 : o.ceil;
    const M = o.mask, L = new Float32Array(w * h), out = new Uint8Array(w * h);
    for (let i = 0; i < w * h; i++) {
      let l = (0.299 * rgba[i * 4] + 0.587 * rgba[i * 4 + 1] + 0.114 * rgba[i * 4 + 2]) / 255;
      l = Math.max(0, Math.min(1, (l - lo) / Math.max(0.01, hi - lo)));
      l = fl + (cl - fl) * l;
      L[i] = o.invert ? 1 - l : l;
    }
    const algo = o.algo || 'atkinson';
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
      const i = y * w + x;
      if (M && !M[i]) continue;
      if (M && o.edge && (x === 0 || y === 0 || x === w - 1 || y === h - 1 || !M[i - 1] || !M[i + 1] || !M[i - w] || !M[i + w])) { out[i] = 1; continue; }
      if (algo === 'bayer') { out[i] = L[i] < (BAYER4[(y % 4) * 4 + (x % 4)] + 0.5) / 16 ? 1 : 0; continue; }
      const v = L[i], n = v < 0.5 ? 0 : 1, k = KERNELS[algo] || KERNELS.atkinson, e = (v - n) / k.div;
      out[i] = n === 0 ? 1 : 0;
      for (const [dx, dy, wt] of k.taps) { const xx = x + dx, yy = y + dy; if (xx >= 0 && xx < w && yy < h) L[yy * w + xx] += e * wt; }
    }
    return out;
  }

export {dither};
