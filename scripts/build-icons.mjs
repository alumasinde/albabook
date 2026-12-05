// Font Awesome, trimmed to the icons AlbaBook actually uses.
//
// The full Free set is ~74 KB of CSS plus up to ~300 KB of fonts. This scans
// the templates, JavaScript and PHP for `fa-<name>` classes, keeps only those
// icon rules (plus Font Awesome's utility classes: fa-spin, fa-fw, sizes…)
// and subsets each webfont to just those glyphs.
//
// Rules for adding icons:
// - Write the class in full somewhere in resources/ or app/ ("fa-scissors").
//   Names built at runtime from parts must also appear in full, e.g. in a
//   comment next to the list they come from (see ReceiptSettings::LOGOS).
// - An unknown name fails the build, so a typo never ships as a blank square.
import { readFileSync, readdirSync, writeFileSync, mkdirSync, statSync } from 'node:fs';
import { join, extname } from 'node:path';
import subsetFont from 'subset-font';

const FA = 'node_modules/@fortawesome/fontawesome-free';

/** Every `fa-*` token in the source tree. */
function scanSources(root) {
  const found = new Map(); // name => first file seen (for error messages)
  const exts = new Set(['.twig', '.js', '.php']);
  const walk = (dir) => {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
      const path = join(dir, entry.name);
      if (entry.isDirectory()) walk(path);
      else if (exts.has(extname(entry.name))) {
        const text = readFileSync(path, 'utf8');
        for (const m of text.matchAll(/(?<![a-z0-9-])fa-([a-z0-9]+(?:-[a-z0-9]+)*)/g)) {
          if (!found.has(m[1])) found.set(m[1], path.slice(root.length + 1));
        }
      }
    }
  };
  for (const dir of ['resources/views', 'resources/js', 'app']) walk(join(root, dir));
  return found;
}

/** Split CSS into top-level blocks, keeping @keyframes/@media whole. */
function topLevelBlocks(css) {
  const blocks = [];
  let depth = 0;
  let start = 0;
  for (let i = 0; i < css.length; i++) {
    if (css[i] === '{') depth++;
    else if (css[i] === '}' && --depth === 0) {
      blocks.push(css.slice(start, i + 1).trim());
      start = i + 1;
    }
  }
  return blocks;
}

export async function buildIcons(root, out) {
  const css = readFileSync(join(root, FA, 'css/all.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
  const blocks = topLevelBlocks(css);

  // Icon rules look like `.fa-house, .fa-home { --fa: "\f015"; }`.
  const iconRule = /^((?:\.fa-[a-z0-9-]+\s*,\s*)*\.fa-[a-z0-9-]+)\s*\{\s*--fa:\s*"\\([0-9a-f]+)";?\s*\}$/;
  const codepoints = new Map(); // icon/alias name => codepoint
  for (const block of blocks) {
    const m = block.match(iconRule);
    if (m) for (const sel of m[1].split(',')) codepoints.set(sel.trim().slice(4), parseInt(m[2], 16));
  }

  // Non-icon class names Font Awesome defines (fa-solid, fa-spin, fa-2x…).
  const utilities = new Set();
  for (const block of blocks) {
    if (iconRule.test(block)) continue;
    for (const m of block.matchAll(/\.fa-([a-z0-9-]+)/g)) utilities.add(m[1]);
  }

  const used = scanSources(root);
  const icons = new Set();
  const unknown = [];
  for (const [name, file] of used) {
    if (codepoints.has(name)) icons.add(name);
    else if (!utilities.has(name)) unknown.push(`fa-${name} (${file})`);
  }
  if (unknown.length) {
    throw new Error('Unknown Font Awesome icons — check the spelling:\n  ' + unknown.join('\n  '));
  }

  // CSS: drop unused icon rules, the v4/v5 compatibility font faces, and
  // point the remaining font faces at the subset woff2 files only.
  const kept = [];
  for (const block of blocks) {
    const m = block.match(iconRule);
    if (m) {
      const selectors = m[1].split(',').map((s) => s.trim()).filter((s) => icons.has(s.slice(4)));
      if (selectors.length) kept.push(`${selectors.join(',')}{--fa:"\\${m[2]}"}`);
      continue;
    }
    if (block.startsWith('@font-face')) {
      if (!/font-family:\s*'Font Awesome 6 (Free|Brands)'/.test(block)) continue; // legacy aliases
      const file = block.match(/fa-(solid-900|regular-400|brands-400)\.woff2/)[1];
      kept.push(block.replace(/src:[^;]+;/, `src:url("../webfonts/fa-${file}.woff2") format("woff2");`).replace(/\s+/g, ' '));
      continue;
    }
    kept.push(block.replace(/\s+/g, ' ').replace(/\s*([{}:;,])\s*/g, '$1'));
  }

  mkdirSync(join(out, 'vendor/fontawesome/css'), { recursive: true });
  mkdirSync(join(out, 'vendor/fontawesome/webfonts'), { recursive: true });
  const header = `/* Font Awesome Free 6 (CC BY 4.0 / SIL OFL 1.1 / MIT), subset to ${icons.size} icons by scripts/build-icons.mjs */\n`;
  writeFileSync(join(out, 'vendor/fontawesome/css/icons.css'), header + kept.join('\n') + '\n');

  // Fonts: each keeps only the glyphs of used icons it contains (a glyph a
  // style lacks is simply absent, exactly as with the full font).
  const text = [...icons].map((name) => String.fromCodePoint(codepoints.get(name))).join('');
  const sizes = {};
  for (const file of ['fa-solid-900', 'fa-regular-400', 'fa-brands-400']) {
    const source = readFileSync(join(root, FA, 'webfonts', `${file}.ttf`));
    const subset = await subsetFont(source, text, { targetFormat: 'woff2' });
    writeFileSync(join(out, 'vendor/fontawesome/webfonts', `${file}.woff2`), subset);
    sizes[file] = subset.length;
  }

  const fullCss = statSync(join(root, FA, 'css/all.min.css')).size;
  const fullFonts = ['fa-solid-900', 'fa-regular-400', 'fa-brands-400']
    .reduce((sum, f) => sum + statSync(join(root, FA, 'webfonts', `${f}.woff2`)).size, 0);
  const keptBytes = Object.values(sizes).reduce((a, b) => a + b, 0) + statSync(join(out, 'vendor/fontawesome/css/icons.css')).size;
  console.log(`Icons: ${icons.size} used — ${Math.round((fullCss + fullFonts) / 1024)} KB → ${Math.round(keptBytes / 1024)} KB`);
}
