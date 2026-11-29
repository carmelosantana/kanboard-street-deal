/* Retro desktop windows and scene painting from the Street Deal prototype. */
import {dither} from './bb-dither.js';

let z = 10;
// Make every .win inside `desk` draggable by its title bar, resizable by .grow, and raise+activate on press.
function windows(desk, canArrange) {
  const activate = w => { desk.querySelectorAll(".win.active").forEach(x => x.classList.remove("active")); w.classList.add("active"); w.style.zIndex = ++z; };
  desk.addEventListener("pointerdown", e => {
    const w = e.target.closest(".win"); if (!w || !desk.contains(w)) return;
    if (!w.classList.contains("active")) activate(w);
    const bar = e.target.closest(".tbar"), grow = e.target.closest(".grow");
    if (!canArrange() || e.target.closest(".box") || (!bar && !grow)) return;
    e.preventDefault();
    const r = w.getBoundingClientRect(), d = desk.getBoundingClientRect(), x0 = e.clientX, y0 = e.clientY;
    const move = ev => {
      if (grow) { w.style.width = Math.max(160, r.width + ev.clientX - x0) + "px"; w.style.height = Math.max(80, r.height + ev.clientY - y0) + "px"; }
      else { w.style.left = Math.max(-r.width + 40, Math.min(d.width - 40, r.left - d.left + desk.scrollLeft + ev.clientX - x0)) + "px"; w.style.top = Math.max(0, Math.min(d.height - 19, r.top - d.top + desk.scrollTop + ev.clientY - y0)) + "px"; }
    };
    const up = () => {
      removeEventListener("pointermove", move);
      removeEventListener("pointerup", up);
      removeEventListener("pointercancel", up);
    };
    addEventListener("pointermove", move); addEventListener("pointerup", up); addEventListener("pointercancel", up);
  });
  desk.addEventListener("click", e => { const b = e.target.closest(".tbar .close"); if (b) { const w = b.closest(".win"); w.hidden = true; } });
  return { activate, show: id => { const w = desk.querySelector("#" + id); if (w) { w.hidden = false; activate(w); } } };
}

// Bake an image into a canvas once, at w×h dots. mode: "duo" (1-bit ink/paper), or "mix" (two-nearest-colour Bayer mix over a ramp).
const hex = h => [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16));
const cache = new Map();
function bake(img, w, h, { mode = "duo", algo = "atkinson", ink = "#16150F", paper = "#F3EFE2", ramp, lo = 0.05, hi = 0.92 } = {}) {
  const key = [img.src, w, h, mode, algo, ink, paper, ramp].join("|"); if (cache.has(key)) return cache.get(key);
  const c = document.createElement("canvas"); c.width = w; c.height = h; const x = c.getContext("2d", { willReadFrequently: true });
  // cover-crop
  const s = Math.max(w / img.naturalWidth, h / img.naturalHeight), sw = w / s, sh = h / s;
  x.imageSmoothingEnabled = true; x.drawImage(img, (img.naturalWidth - sw) / 2, (img.naturalHeight - sh) / 2, sw, sh, 0, 0, w, h);
  const d = x.getImageData(0, 0, w, h), px = d.data;
  if (mode === "mix") {
    const R = (ramp || ["#1F2A1C", "#4F7A46", "#9FB37A", "#3F6A8C", "#9CB8C9", "#A8862E", "#E6DCB8", "#F3EFE2"]).map(hex);
    const A = new Uint8Array(w * h), B = new Uint8Array(w * h), g = new Uint8ClampedArray(w * h * 4);
    for (let i = 0; i < w * h; i++) {
      const p = [px[i * 4], px[i * 4 + 1], px[i * 4 + 2]]; let a = 0, b = 1, da = 1e9, db = 1e9;
      R.forEach((r, k) => { const dd = (r[0] - p[0]) ** 2 + (r[1] - p[1]) ** 2 + (r[2] - p[2]) ** 2; if (dd < da) { db = da; b = a; da = dd; a = k; } else if (dd < db) { db = dd; b = k; } });
      // t = how far p sits from A toward B, projected on the A→B segment
      const ab = R[b].map((v, j) => v - R[a][j]), ap = p.map((v, j) => v - R[a][j]), L2 = ab.reduce((s, v) => s + v * v, 0) || 1;
      const t = Math.max(0, Math.min(1, ab.reduce((s, v, j) => s + v * ap[j], 0) / L2));
      A[i] = a; B[i] = b; g[i * 4] = g[i * 4 + 1] = g[i * 4 + 2] = t * 255;
    }
    const bits = dither(g, w, h, { algo: "bayer", lo: 0, hi: 1, floor: 0, ceil: 1 });
    for (let i = 0; i < w * h; i++) { const r = R[bits[i] ? A[i] : B[i]]; px[i * 4] = r[0]; px[i * 4 + 1] = r[1]; px[i * 4 + 2] = r[2]; px[i * 4 + 3] = 255; }
  } else {
    const bits = dither(px, w, h, { algo, lo, hi, floor: 0, ceil: 1 }), I = hex(ink), P = hex(paper);
    for (let i = 0; i < w * h; i++) { const r = bits[i] ? I : P; px[i * 4] = r[0]; px[i * 4 + 1] = r[1]; px[i * 4 + 2] = r[2]; px[i * 4 + 3] = 255; }
  }
  x.putImageData(d, 0, 0); cache.set(key, c); return c;
}
const load = src => new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = src; });
// Paint a baked image into a visible canvas at an integer scale.
async function paint(canvas, src, w, h, scale, opts) {
  const img = await load(src), b = bake(img, w, h, opts);
  canvas.width = w; canvas.height = h; canvas.style.width = w * scale + "px"; canvas.style.height = h * scale + "px";
  canvas.getContext("2d").drawImage(b, 0, 0);
}
export {windows, paint};
