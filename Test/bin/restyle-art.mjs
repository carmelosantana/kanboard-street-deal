#!/usr/bin/env node
// Restyles a public-domain reference photo into a Street Deal city scene on the shared ComfyUI box
// (Qwen-Image-Edit 2509 + Lightning 8-step LoRA, cfg 1). One job at a time, only while the queue is empty;
// never clears or interrupts the queue. Writes <id>-full.png and <id>.json provenance to OUT.
//   COMFYUI_URL=<base-url> node Test/bin/restyle-art.mjs <picks.json> <out-dir> [id ...]  (SEED_BASE overrides the seed base for rerolls)
// picks.json: [{scene, title, licence, original_url, description_page, ref_path}]
import { readFileSync, writeFileSync, existsSync, mkdirSync } from 'node:fs';
import { basename, join } from 'node:path';

const BASE = process.env.COMFYUI_URL;
if (!BASE) { console.error('set COMFYUI_URL to the ComfyUI base URL'); process.exit(2); }
const [picksPath, OUT, ...wanted] = process.argv.slice(2);
if (!picksPath || !OUT) { console.error('usage: restyle.mjs <picks.json> <out-dir> [id ...]  (SEED_BASE overrides the seed base for rerolls)'); process.exit(2); }
mkdirSync(OUT, { recursive: true });

const STYLE = 'Repaint this photo as hand-painted background art for a late-1980s point-and-click adventure game: '
  + 'night time, rain-wet streets reflecting street lights, moody blue and amber palette, visible painterly brush strokes, '
  + 'slightly simplified shapes. Keep the same place, buildings and composition. Remove every sign, letter, number, logo, '
  + 'poster, graffiti and licence plate: replace them with blank walls, plain panels or unlit glass. '
  + 'Remove all people from the foreground.';
const EXTRA = {
  times: ' Turn the other signs into large smooth glowing panels of pure colour with no writing. Then add one big flashing pink and yellow neon sign on the building front that reads exactly "PEEP SHOW", the only words in the picture.',
  patrol: ' Keep the police car with its red and blue roof lights glowing, but with plain unmarked doors. Remove the metal crowd barricade in front of the car completely so the whole car is visible on an empty wet street.',
  coney: ' Early evening, not deep night: a glowing violet dusk sky. Make the scene very bright, vivid and festive: the ferris wheel, the roller coaster and the booths blaze with thousands of warm and coloured bulbs, glowing against the night sky and reflected on the wet boardwalk. The tall vertical sign beside the coaster must show only a column of plain glowing bulbs, no letters.',
  queens: ' Frame it from street level directly beneath the elevated subway: the dark steel girders, rivets and cross-beams of the overhead track fill the whole top half of the picture, rows of steel columns line the street, and street light falls through the gaps in the track onto the wet road and the cars.',
};

const graph = (image, prompt, seed) => ({
  1: { class_type: 'UNETLoader', inputs: { unet_name: 'qwen-image-edit/qwen_image_edit_2509_fp8_e4m3fn.safetensors', weight_dtype: 'default' } },
  2: { class_type: 'LoraLoaderModelOnly', inputs: { model: ['1', 0], lora_name: 'qwen-image-edit-lightning/Qwen-Image-Edit-2509-Lightning-8steps-V1.0-bf16.safetensors', strength_model: 1 } },
  3: { class_type: 'ModelSamplingAuraFlow', inputs: { model: ['2', 0], shift: 3 } },
  4: { class_type: 'CLIPLoader', inputs: { clip_name: 'qwen/qwen_2.5_vl_7b_fp8_scaled.safetensors', type: 'qwen_image' } },
  5: { class_type: 'VAELoader', inputs: { vae_name: 'qwen-image/qwen_image_vae.safetensors' } },
  6: { class_type: 'LoadImage', inputs: { image } },
  7: { class_type: 'ImageScaleToTotalPixels', inputs: { image: ['6', 0], upscale_method: 'lanczos', megapixels: 1, resolution_steps: 16 } },
  8: { class_type: 'TextEncodeQwenImageEditPlus', inputs: { clip: ['4', 0], prompt, vae: ['5', 0], image1: ['7', 0] } },
  9: { class_type: 'TextEncodeQwenImageEditPlus', inputs: { clip: ['4', 0], prompt: '', vae: ['5', 0], image1: ['7', 0] } },
  10: { class_type: 'VAEEncode', inputs: { pixels: ['7', 0], vae: ['5', 0] } },
  11: { class_type: 'KSampler', inputs: { model: ['3', 0], positive: ['8', 0], negative: ['9', 0], latent_image: ['10', 0], seed, steps: 8, cfg: 1, sampler_name: 'euler', scheduler: 'simple', denoise: 1 } },
  12: { class_type: 'VAEDecode', inputs: { samples: ['11', 0], vae: ['5', 0] } },
  13: { class_type: 'SaveImage', inputs: { images: ['12', 0], filename_prefix: 'streetdeal-city' } },
});

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const call = async (path, body) => (await fetch(BASE + path, body ? { method: 'POST', body: JSON.stringify(body) } : {})).json();
const picks = JSON.parse(readFileSync(picksPath, 'utf8'));

for (const [index, pick] of picks.entries()) {
  const id = pick.scene;
  if (wanted.length && !wanted.includes(id)) continue;
  if (existsSync(join(OUT, `${id}-full.png`))) continue;
  for (;;) {
    const q = await call('/queue');
    if (!q.queue_running.length && !q.queue_pending.length) break;
    process.stderr.write('queue busy, waiting\n');
    await sleep(15000);
  }
  const form = new FormData();
  form.append('image', new Blob([readFileSync(pick.ref_path)]), `streetdeal-ref-${id}-${basename(pick.ref_path)}`);
  form.append('overwrite', 'true');
  const up = await (await fetch(`${BASE}/upload/image`, { method: 'POST', body: form })).json();
  const prompt = STYLE + (EXTRA[id] ?? '');
  const seed = Number(process.env.SEED_BASE ?? 7593500) + index;
  const workflow = graph(up.name, prompt, seed);
  const res = await call('/prompt', { prompt: workflow });
  if (!res.prompt_id) { console.error(id, JSON.stringify(res).slice(0, 500)); process.exit(1); }
  let out;
  for (;;) {
    await sleep(3000);
    const hist = await call(`/history/${res.prompt_id}`);
    const h = hist[res.prompt_id];
    if (h?.status?.status_str === 'error') { console.error(id, JSON.stringify(h.status).slice(0, 800)); process.exit(1); }
    if (h?.outputs?.[13]) { out = h.outputs[13].images[0]; break; }
  }
  const img = await fetch(`${BASE}/view?filename=${encodeURIComponent(out.filename)}&subfolder=${encodeURIComponent(out.subfolder)}&type=${out.type}`);
  writeFileSync(join(OUT, `${id}-full.png`), Buffer.from(await img.arrayBuffer()));
  writeFileSync(join(OUT, `${id}.json`), JSON.stringify({
    id, ai_generated: true, generated: new Date().toISOString().slice(0, 10),
    reference: { title: pick.title, licence: pick.licence, original_url: pick.original_url, description_page: pick.description_page },
    model: 'qwen_image_edit_2509_fp8 + Lightning 8-step', prompt, seed,
    output: 'centre-cropped to 960x544, downscaled to 480x272 (Lanczos)', workflow_api: workflow,
  }, null, 1) + '\n');
  console.log(`saved ${id}`);
}
