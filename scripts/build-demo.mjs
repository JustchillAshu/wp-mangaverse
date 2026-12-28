/* Draws the demo artwork: node scripts/build-demo.mjs (needs Playwright with Chromium). */
import { createRequire } from 'node:module';
import { mkdir, rm, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import series from './demo-content.mjs';
const require = createRequire(import.meta.url);
let playwright; try { playwright = require('playwright'); } catch { playwright = require(path.join(process.env.APPDATA || '', 'npm/node_modules/playwright')); }
const out = fileURLToPath(new URL('../assets/demo/', import.meta.url));
const W = 800, H = 1200;
let seed = 1; const rnd = () => (seed = seed * 16807 % 2147483647) / 2147483647, between = (a, b) => a + rnd() * (b - a);
const times = (n, f) => Array.from({ length: n }, (_, i) => f(i)).join('');
const esc = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;');
const skies = {
  palace: { day: ['#a9c6e8', '#f3e3d0'], dusk: ['#3b2447', '#d9774f'], night: ['#0e1230', '#46315f'] },
  city: { day: ['#7fb6dd', '#e9f3f2'], dusk: ['#2f2a5a', '#f0845c'], night: ['#080c20', '#23406b'] },
  sea: { day: ['#4fb3e0', '#e6f7f2'], dusk: ['#5a3a78', '#ffab66'], night: ['#071326', '#1d5470'] },
  school: { day: ['#8fd0f0', '#fdf6e0'], dusk: ['#7b6bb0', '#ffc59a'], night: ['#1b2145', '#4c5a8f'] },
  orchard: { day: ['#cfb98d', '#f4e7c4'], dusk: ['#6b2d2a', '#f2a054'], night: ['#120f1c', '#4d2f3d'] },
};
const dim = { day: 0, dusk: .22, night: .45 };
let uid = 0;
function sky(scene, time, w, h) {
  const [a, b] = skies[scene][time], id = 's' + uid++;
  const light = time === 'night' ? `<circle cx="${w * .78}" cy="${h * .2}" r="${w * .07}" fill="#fff6dc"/>` + times(50, () => `<circle cx="${rnd() * w}" cy="${rnd() * h * .6}" r="${between(.6, 2)}" fill="#fff" opacity="${between(.3, .9)}"/>`)
    : time === 'dusk' ? `<circle cx="${w * .7}" cy="${h * .5}" r="${w * .11}" fill="#ffe0a3" opacity=".9"/>`
      : times(3, i => `<g fill="#fff" opacity=".85" transform="translate(${w * (.15 + i * .33)} ${h * between(.1, .25)})"><ellipse rx="70" ry="20"/><ellipse cx="-22" cy="-14" rx="30" ry="20"/><ellipse cx="18" cy="-20" rx="36" ry="26"/></g>`);
  return `<linearGradient id="${id}" x2="0" y2="1"><stop stop-color="${a}"/><stop offset="1" stop-color="${b}"/></linearGradient><rect width="${w}" height="${h}" fill="url(#${id})"/>${light}`;
}
const scenes = {
  palace(v, w, h, t) {
    const lit = t === 'day' ? '#f6d9a6' : '#ffb347';
    if (v === 'a') return times(5, i => { const x = i * w / 5 + 10, tall = h * (i === 2 ? .62 : between(.34, .46)); return `<g fill="${i % 2 ? '#3a2b4c' : '#4a3560'}"><rect x="${x}" y="${h - tall}" width="${w / 5 - 20}" height="${tall}"/><path d="M${x - 10} ${h - tall}L${x + w / 10 - 10} ${h - tall - h * .15}L${x + w / 5 - 10} ${h - tall}Z" fill="#8c3b3b"/></g>` + times(3, k => `<path d="M${x + w / 10 - 24} ${h - tall + 60 + k * 90}v-26a14 14 0 0 1 28 0v26z" fill="${lit}"/>`); }) + `<path d="M0 ${h * .9}Q${w / 2} ${h * .82} ${w} ${h * .9}V${h}H0Z" fill="#e8ecf6"/>` + times(40, () => `<circle cx="${rnd() * w}" cy="${rnd() * h}" r="${between(1.5, 4)}" fill="#fff" opacity=".8"/>`);
    return `<rect width="${w}" height="${h}" fill="#33233a"/><path d="M${w * .32} ${h}V${h * .42}a${w * .18} ${w * .18} 0 0 1 ${w * .36} 0V${h}Z" fill="#1b1220"/><circle cx="${w / 2}" cy="${h * .78}" r="${w * .42}" fill="#ff8a3c" opacity=".22"/>` + times(7, i => `<path d="M${w * (.36 + i * .045)} ${h * .95}q-26-60 6-${between(80, 190)}q34 80 14 ${between(80, 180)}z" fill="${['#ff7a2f', '#ffb347', '#ffe08a'][i % 3]}"/>`) + [0.06, .8].map(x => `<rect x="${w * x}" width="${w * .13}" height="${h}" fill="#4d3757"/><rect x="${w * x - 12}" width="${w * .13 + 24}" height="34" fill="#6d5078"/>`).join('');
  },
  city(v, w, h, t) {
    const near = t === 'day' ? '#5b7590' : '#121a35', far = t === 'day' ? '#9db7c9' : '#24365f', win = t === 'day' ? '#dcebf2' : '#ffd98a';
    const row = (c, base, max) => { let s = '', x = -20; while (x < w) { const bw = between(60, 120), bh = between(max * .45, max); s += `<rect x="${x}" y="${base - bh}" width="${bw}" height="${bh + 9}" fill="${c}"/>`; for (let a = x + 12; a < x + bw - 14; a += 20) for (let b = base - bh + 14; b < base - 10; b += 26) if (rnd() > .55) s += `<rect x="${a}" y="${b}" width="9" height="13" fill="${win}" opacity=".85"/>`; x += bw + 4; } return s; };
    if (v === 'a') return row(far, h, h * .7) + row(near, h, h * .42);
    return row(far, h * .82, h * .5) + `<rect y="${h * .8}" width="${w}" height="${h * .2}" fill="${t === 'day' ? '#8a8f98' : '#1c2136'}"/><rect y="${h * .77}" width="${w}" height="${h * .04}" fill="${t === 'day' ? '#a9aeb6' : '#2d3453'}"/><path d="M${w * .9} ${h * .8}V${h * .3}M${w * .84} ${h * .38}H${w * .96}M${w * .86} ${h * .46}H${w * .94}" stroke="${near}" stroke-width="7" fill="none"/>`;
  },
  sea(v, w, h, t) {
    const c = { day: ['#2a8fbd', '#1f6f9c', '#175a82'], dusk: ['#a45a78', '#7a3f6e', '#4f2d5c'], night: ['#15466a', '#0f3554', '#0a2740'] }[t];
    const waves = (y, col, a) => { let d = `M0 ${y}`; for (let x = 0; x < w; x += 80) d += `q20-${a} 40 0t40 0`; return `<path d="${d}V${h}H0Z" fill="${col}"/>`; };
    const boat = (x, y, k) => `<g transform="translate(${x} ${y}) scale(${k})"><path d="M-130-20H130L95 44H-90Z" fill="#7a4a2b"/><path d="M-130-20H130l-6 14H-122Z" fill="#a56a3e"/><path d="M0-20V-270" stroke="#4a2c1a" stroke-width="9"/><path d="M8-262Q120-170 104-46H8Z" fill="#fff3dc"/><path d="M-8-230Q-90-150-84-46H-8Z" fill="#f2dcb8"/><path d="M0-270l44 14-44 14z" fill="#c0392b"/></g>`;
    if (v === 'a') return waves(h * .66, c[0], 14) + boat(w * .4, h * .74, h / 760) + waves(h * .78, c[1], 18) + waves(h * .88, c[2], 22);
    return waves(h * .5, c[0], 12) + `<path d="M0 ${h * .78}H${w}V${h}H0Z" fill="#8a5a35"/>` + times(8, i => `<path d="M0 ${h * .8 + i * 24}H${w}" stroke="#6d4425" stroke-width="3"/>`) + `<path d="M0 ${h * .62}H${w}" stroke="#a56a3e" stroke-width="16"/>` + times(7, i => `<rect x="${i * w / 6 - 8}" y="${h * .62}" width="16" height="${h * .17}" fill="#a56a3e"/>`);
  },
  school(v, w, h, t) {
    if (v === 'a') return `<rect x="${w * .12}" y="${h * .42}" width="${w * .76}" height="${h * .5}" fill="#e9c9a2"/><rect x="${w * .42}" y="${h * .2}" width="${w * .16}" height="${h * .7}" fill="#d9a77c"/><path d="M${w * .4} ${h * .2}L${w / 2} ${h * .06}L${w * .6} ${h * .2}Z" fill="#a4484a"/><circle cx="${w / 2}" cy="${h * .3}" r="${w * .05}" fill="#fff" stroke="#5d4037" stroke-width="5"/><path d="M${w / 2} ${h * .3}v-24M${w / 2} ${h * .3}h16" stroke="#5d4037" stroke-width="5"/>` + times(12, i => `<rect x="${w * (.16 + (i % 6) * .055 + (i % 6 > 2 ? .29 : 0))}" y="${h * (.5 + Math.floor(i / 6) * .18)}" width="${w * .04}" height="${h * .1}" fill="${t === 'day' ? '#bfe3f2' : '#ffe39c'}"/>`) + `<rect y="${h * .9}" width="${w}" height="${h * .1}" fill="#7fb069"/>` + [.06, .94].map(x => `<rect x="${w * x - 9}" y="${h * .7}" width="18" height="${h * .22}" fill="#7a5638"/><circle cx="${w * x}" cy="${h * .62}" r="${h * .13}" fill="#6aa15a"/>`).join('');
    const wall = t === 'day' ? '#f3e6cf' : '#c9a9b8';
    return `<path d="M0 0H${w}V${h}H0ZM${w * .08} ${h * .1}V${h * .62}H${w * .92}V${h * .1}Z" fill="${wall}" fill-rule="evenodd"/>` + [.08, .36, .64, .92].map(x => `<rect x="${w * x - 7}" y="${h * .1}" width="14" height="${h * .52}" fill="#fffaf0"/>`).join('') + `<rect x="${w * .06}" y="${h * .6}" width="${w * .88}" height="18" fill="#fffaf0"/><rect y="${h * .86}" width="${w}" height="${h * .14}" fill="#b88b5e"/>`;
  },
  orchard(v, w, h, t) {
    const hill = { day: '#8f8a4f', dusk: '#5a3a30', night: '#231c2a' }[t], leaf = { day: '#6d8b3c', dusk: '#6b5a2e', night: '#2f4034' }[t];
    const tree = (x, y, k) => `<g transform="translate(${x} ${y}) scale(${k})"><path d="M-9 0Q-4-70-34-104M4-60Q20-90 36-110M-9 0H11Q6-70 4-120" stroke="#4a3526" stroke-width="14" fill="none"/><circle cx="-38" cy="-128" r="46" fill="${leaf}"/><circle cx="36" cy="-134" r="50" fill="${leaf}"/><circle cy="-170" r="54" fill="${leaf}"/>${[[-50, -118], [-14, -176], [30, -128], [54, -152], [8, -140]].map(p => `<circle cx="${p[0]}" cy="${p[1]}" r="8" fill="#e2412f"/>`).join('')}</g>`;
    const ruins = `<g fill="${hill}" opacity=".6"><path d="M${w * .06} ${h * .7}V${h * .3}l36-24 10 46 30-10V${h * .7}ZM${w * .72} ${h * .7}V${h * .38}l50 26V${h * .24}l40 20V${h * .7}Z"/></g>`;
    if (v === 'a') return ruins + `<path d="M0 ${h * .74}Q${w / 2} ${h * .5} ${w} ${h * .74}V${h}H0Z" fill="${hill}"/>` + [.2, .38, .56, .74].map((x, i) => tree(w * x, h * (.72 - (i % 3 ? .07 : 0)), h / 900)).join('');
    return `<path d="M0 ${h * .76}Q${w / 2} ${h * .68} ${w} ${h * .76}V${h}H0Z" fill="${hill}"/>` + tree(w * .08, h * .86, h / 420) + tree(w * .95, h * .88, h / 400);
  },
};
function person(x, y, k, c, mood) {
  const dark = '#241a22', brow = { happy: [0, -2], sad: [-7, 4], shock: [-6, -8], flat: [-1, -2] }[mood] || [0, 0];
  const back = { long: '<path d="M-58-250Q-70-120-52-84H52Q70-120 58-250Z"/>', bob: '<path d="M-58-250Q-66-172-46-160H46Q66-172 58-250Z"/>', tail: '<path d="M30-300Q110-290 92-150Q80-110 64-96Q74-180 34-250Z"/>', bun: '<circle cx="0" cy="-338" r="27"/>', hood: '<path d="M-68-240Q-72-340 0-342Q72-340 68-240Q70-170 40-156H-40Q-70-170-68-240Z"/>' }[c.hair] || '';
  const fringe = { spiky: 'M-58-236L-66-290L-42-282L-40-322L-10-296L8-332L26-296L52-314L48-280L68-276L58-232Q48-268 20-272L10-254L-4-274L-22-252L-30-272Q-52-262-58-236Z', hood: 'M-46-236Q-50-296 0-298Q50-296 46-236Q34-274 2-276Q-30-272-46-236Z' }[c.hair] || 'M-58-226Q-66-316 0-318Q66-316 58-226Q50-262 26-276Q-4-250-40-262Q-54-250-58-226Z';
  const eye = s => mood === 'happy' ? `<path d="M${s * 24 - 11}-222q11-14 22 0" stroke="${dark}" stroke-width="5" fill="none" stroke-linecap="round"/>` : `<ellipse cx="${s * 24}" cy="-224" rx="${mood === 'shock' ? 12 : 10}" ry="${mood === 'shock' ? 16 : 13}" fill="${mood === 'shock' ? '#fff' : dark}" ${mood === 'shock' ? `stroke="${dark}" stroke-width="3"` : ''}/><circle cx="${s * 24}" cy="-223" r="${mood === 'shock' ? 5 : 0}" fill="${dark}"/>${mood === 'shock' ? '' : `<circle cx="${s * 24 + 3}" cy="-229" r="4" fill="#fff"/>`}`;
  const mouth = { happy: `<path d="M-13-194Q0-176 13-194Z" fill="#a33b3b"/>`, sad: `<path d="M-9-188q9-8 18 0" stroke="#8c3b3b" stroke-width="4" fill="none" stroke-linecap="round"/>`, shock: '<ellipse cy="-188" rx="8" ry="11" fill="#7a2b2b"/>' }[mood] || `<path d="M-8-190H8" stroke="#8c3b3b" stroke-width="4" stroke-linecap="round"/>`;
  return `<g transform="translate(${x} ${y}) scale(${k})"><g fill="${c.hc}">${back}</g><path d="M-96 20Q-92-108-40-138H40Q92-108 96 20Z" fill="${c.top}"/><path d="M-62-60Q-70-10-66 20M62-60Q70-10 66 20" stroke="#000" stroke-opacity=".18" stroke-width="5" fill="none"/><path d="M-18-176H18V-136Q0-116-18-136Z" fill="${c.skin}"/><path d="M-18-166Q0-148 18-166V-176H-18Z" fill="#000" opacity=".12"/><path d="M-42-138L0-96L42-138L24-146L0-122L-24-146Z" fill="${c.trim || '#000'}" opacity="${c.trim ? 1 : .22}"/><path d="M-52-240Q-54-296 0-298Q54-296 52-240Q50-184 0-166Q-50-184-52-240Z" fill="${c.skin}"/><g fill="${c.hc}"><path d="${fringe}"/></g>${eye(-1)}${eye(1)}<path d="M-36 ${-246 + brow[1] + brow[0] * -1}L-14 ${-246 + brow[1] + brow[0]}M36 ${-246 + brow[1] + brow[0] * -1}L14 ${-246 + brow[1] + brow[0]}" stroke="${c.hc}" stroke-width="5" stroke-linecap="round"/><path d="M-2-208l-3 7h6" stroke="#000" stroke-opacity=".25" stroke-width="3" fill="none"/>${mouth}${mood === 'sad' || mood === 'happy' ? '<g fill="#ff6b6b" opacity=".28"><ellipse cx="-34" cy="-202" rx="10" ry="6"/><ellipse cx="34" cy="-202" rx="10" ry="6"/></g>' : ''}</g>`;
}
const robot = (x, y, k) => `<g transform="translate(${x} ${y}) scale(${k})"><path d="M-150 20Q-160-120-110-150H110Q160-120 150 20Z" fill="#7d8471"/><path d="M-110-150H110L90-110H-90Z" fill="#5d6454"/><circle cx="-128" cy="-104" r="38" fill="#69705e"/><circle cx="128" cy="-104" r="38" fill="#8a4b32"/><rect x="-30" y="-176" width="60" height="32" fill="#474d40"/><path d="M-84-176V-276Q-84-306-54-306H54Q84-306 84-276V-176Z" fill="#8f9782"/><path d="M-84-206H84V-176H-84Z" fill="#6f7664"/><rect x="-64" y="-272" width="128" height="44" rx="22" fill="#20241d"/><circle cx="0" cy="-250" r="30" fill="#ffb347" opacity=".35"/><circle cx="0" cy="-250" r="15" fill="#ffcf70"/><path d="M46-306V-350" stroke="#474d40" stroke-width="7"/><circle cx="46" cy="-354" r="9" fill="#e2412f"/><text x="0" y="-52" text-anchor="middle" font-family="Impact" font-size="62" fill="#d8d2b8" opacity=".85">9</text><path d="M-100-90l26 30M70-20l24-34" stroke="#474d40" stroke-width="5"/></g>`;
const radio = (x, y, k) => `<g transform="translate(${x} ${y}) scale(${k})"><circle cy="-120" r="190" fill="#5ef0d0" opacity=".14"/><path d="M70-210L130-350" stroke="#aab" stroke-width="6"/><circle cx="130" cy="-352" r="8" fill="#e8584f"/><rect x="-150" y="-210" width="300" height="190" rx="22" fill="#8a4f33"/><rect x="-134" y="-194" width="268" height="158" rx="12" fill="#6d3c26"/><circle cx="-66" cy="-114" r="56" fill="#2b1a12"/>${times(5, i => `<path d="M-108 ${-142 + i * 14}H-24" stroke="#9a7a5a" stroke-width="4"/>`)}<rect x="14" y="-178" width="104" height="52" rx="6" fill="#d8fff4"/><path d="M24-152H108M80-172V-132" stroke="#1d6b5c" stroke-width="4"/><circle cx="40" cy="-82" r="20" fill="#e3c08a"/><circle cx="94" cy="-82" r="20" fill="#e3c08a"/>${times(3, i => `<path d="M${-190 - i * 26}-${160 + i * 14}q-20 40 0 ${80 + i * 28}M${190 + i * 26}-${160 + i * 14}q20 40 0 ${80 + i * 28}" stroke="#5ef0d0" stroke-width="6" fill="none" opacity="${.9 - i * .25}"/>`)}</g>`;
const figure = (c, x, y, k, mood) => c.kind === 'robot' ? robot(x, y, k * .92) : c.kind === 'radio' ? radio(x, y, k) : person(x, y, k, c, mood);
function wrap(t, max) { const l = ['']; for (const w of t.split(' ')) { if ((l.at(-1) + ' ' + w).trim().length > max) l.push(w); else l[l.length - 1] = (l.at(-1) + ' ' + w).trim(); } return l; }
function bubble(x, y, text, tx, ty, machine) {
  const l = wrap(text, machine ? 20 : 21), w = Math.max(...l.map(s => s.length)) * (machine ? 16 : 14.5) + 76, h = l.length * 34 + 54, X = Math.max(w / 2 + 18, Math.min(760 - w / 2 - 18, x));
  const tail = `<path d="M${X - 18} ${y + h / 2 - 12}L${tx} ${ty}L${X + 22} ${y + h / 2 - 14}Z" fill="#fff" stroke="#15131c" stroke-width="4" stroke-linejoin="round"/>`;
  const body = machine ? `<rect x="${X - w / 2}" y="${y - h / 2}" width="${w}" height="${h}" rx="10" fill="#fff" stroke="#15131c" stroke-width="4"/>` : `<rect x="${X - w / 2}" y="${y - h / 2}" width="${w}" height="${h}" rx="${Math.min(h / 2, 52)}" fill="#fff" stroke="#15131c" stroke-width="4"/>`;
  return tail + body + `<path d="M${X - 15} ${y + h / 2 - 8}H${X + 18}V${y + h / 2 - 2}H${X - 13}Z" fill="#fff"/>` + l.map((s, i) => `<text x="${X}" y="${y + 9 + (i - (l.length - 1) / 2) * 34}" text-anchor="middle" font-family="${machine ? 'Consolas,monospace' : 'Comic Sans MS'}" font-weight="${machine ? 700 : 400}" font-size="27" fill="#15131c">${esc(s)}</text>`).join('');
}
function caption(text) { const l = wrap(text, 34), w = Math.max(...l.map(s => s.length)) * 14 + 44; return `<rect x="22" y="22" width="${w}" height="${l.length * 34 + 26}" fill="#fffbe8" stroke="#15131c" stroke-width="4"/>` + l.map((s, i) => `<text x="44" y="${62 + i * 34}" font-family="Comic Sans MS" font-style="italic" font-size="26" fill="#15131c">${esc(s)}</text>`).join(''); }
function panel(s, line, y, h, flip) {
  const [place, who, said] = line.split('|'), [v, time] = place.split(' '), w = 760, id = 'p' + uid++;
  const cast = who ? who.split(',').map(c => c.split(':')) : [], [, speaker, text] = /^(\w): (.*)$/s.exec(said);
  const spots = cast.length === 2 ? [w * .27, w * .73] : [flip ? w * .66 : w * .36], k = h / (cast.length === 2 ? 420 : 385), base = h + 34 * k;
  const isCaption = speaker === (s.cap || 'N'), at = cast.findIndex(c => c[0] === speaker), sx = spots[Math.max(0, at)];
  const chars = cast.map((c, i) => figure(s.cast[c[0]], spots[i], c[0] === 'J' ? h - 30 : base, k * (s.cast[c[0]].kind === 'radio' ? .95 : 1), c[1])).join('');
  const tint = dim[time] ? `<rect width="${w}" height="${h}" fill="#1a1440" opacity="${dim[time] * .45}"/>` : '';
  const talk = isCaption ? caption(text) : bubble(cast.length === 2 ? w / 2 : flip ? w * .27 : w * .74, 88, text, sx + (cast.length === 2 ? 0 : flip ? -50 : 50) * k, h - 215 * k, ['robot', 'radio'].includes(s.cast[speaker].kind));
  return `<g transform="translate(20 ${y})"><clipPath id="${id}"><rect width="${w}" height="${h}" rx="4"/></clipPath><g clip-path="url(#${id})">${sky(s.scene, time, w, h)}${scenes[s.scene](v, w, h, time)}${tint}${chars}${talk}</g><rect width="${w}" height="${h}" rx="4" fill="none" stroke="#15131c" stroke-width="6"/></g>`;
}
const svg = body => `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}">${body}</svg>`;
function heading(s, title, sub, y, size) { const l = wrap(title, 13); return l.map((t, i) => `<text x="400" y="${y + i * size * 1.02}" text-anchor="middle" font-family="${s.font}" font-weight="700" font-size="${size}" fill="#fffaf0" stroke="#15131c" stroke-width="14" stroke-linejoin="round" paint-order="stroke">${esc(t)}</text>`).join('') + `<text x="400" y="${y + l.length * size + 4}" text-anchor="middle" font-family="${s.font}" font-size="30" fill="${s.accent}" stroke="#15131c" stroke-width="7" paint-order="stroke">${esc(sub)}</text>`; }
const shade = '<linearGradient id="shade" x2="0" y2="1"><stop stop-color="#000" stop-opacity=".45"/><stop offset=".45" stop-color="#000" stop-opacity="0"/></linearGradient><rect width="800" height="1200" fill="url(#shade)"/>';
function cover(s) { const c = Object.values(s.cast); return svg(sky(s.scene, 'dusk', W, H) + scenes[s.scene]('a', W, H, 'dusk') + shade + figure(c.at(-1), 555, 1230, 1.75, 'flat') + figure(c[0], 290, 1260, 2.15, 'flat') + heading(s, s.title, s.tagline.length > 38 ? '' : s.tagline, 190, 104)); }
function opener(s, n, title) { const time = ['night', 'dusk', 'day', 'dusk', 'night'][n - 1]; return svg(sky(s.scene, time, W, H) + scenes[s.scene](n % 2 ? 'a' : 'b', W, H, time) + shade + figure(Object.values(s.cast)[(n - 1) % 2], 400, 1240, 1.9, n % 2 ? 'flat' : 'happy') + heading(s, title, `${s.title} · Chapter ${n}`, 210, 76)); }
const page = (s, a, b, n) => svg(`<rect width="800" height="1200" fill="#fdfcf8"/>${panel(s, a, 14, n % 2 ? 610 : 540, false)}${panel(s, b, n % 2 ? 640 : 570, n % 2 ? 546 : 616, true)}`);

await rm(out, { recursive: true, force: true }); await mkdir(out, { recursive: true });
const browser = await playwright.chromium.launch(), tab = await browser.newPage({ viewport: { width: W, height: H } });
async function save(file, markup) {
  await tab.setContent(`<body style="margin:0">${markup}</body>`);
  const png = (await tab.screenshot()).toString('base64');
  const webp = await tab.evaluate(async data => { const i = new Image(); i.src = 'data:image/png;base64,' + data; await i.decode(); const c = document.createElement('canvas'); c.width = i.width; c.height = i.height; c.getContext('2d').drawImage(i, 0, 0); return c.toDataURL('image/webp', .8).split(',')[1]; }, png);
  await writeFile(path.join(out, file), Buffer.from(webp, 'base64'));
}
const data = [];
for (const [index, s] of series.entries()) {
  seed = 1000 + index * 77; await mkdir(path.join(out, s.slug));
  await save(`${s.slug}/cover.webp`, cover(s));
  for (const [c, [title, lines]] of s.chapters.entries()) {
    await save(`${s.slug}/${c + 1}-1.webp`, opener(s, c + 1, title));
    for (let p = 0; p < 3; p++) await save(`${s.slug}/${c + 1}-${p + 2}.webp`, page(s, lines[p * 2], lines[p * 2 + 1], c + p));
  }
  const { slug, title, type, status, author, artist, genres, tags, excerpt, synopsis } = s;
  data.push({ slug, title, type, status, author, artist, genres, tags, excerpt, synopsis, chapters: s.chapters.map(c => c[0]) });
}
await browser.close();
await writeFile(path.join(out, 'demo.json'), JSON.stringify(data, null, 1) + '\n');
console.log(`${data.length} series drawn.`);
