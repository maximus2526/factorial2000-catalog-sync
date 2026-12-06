// Renders the WordPress.org icon + banner (HTML → PNG) via Playwright (or headless Chrome fallback).
import { writeFile, mkdir } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const out = path.join(root, 'wp-org');
await mkdir(out, { recursive: true });

const shotUpdate = pathToFileURL(path.join(root, 'video', 'assets', 'update.png')).href;
const iconPng = pathToFileURL(path.join(root, 'video', 'assets', 'icon.png')).href;

const ICON = (s) => `<!doctype html><body style="margin:0;width:${s}px;height:${s}px;overflow:hidden">
<svg xmlns="http://www.w3.org/2000/svg" width="${s}" height="${s}" viewBox="0 0 256 256">
<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#4f6dff"/><stop offset="1" stop-color="#2a3fc4"/></linearGradient>
<linearGradient id="s" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".22"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient></defs>
<rect width="256" height="256" rx="56" fill="url(#g)"/><rect width="256" height="128" rx="56" fill="url(#s)"/>
<g fill="none" stroke="#fff" stroke-width="16" stroke-linecap="round" stroke-linejoin="round">
<path d="M58 118a72 72 0 0 1 124-42"/><path d="M186 52v28h-28"/>
<path d="M198 138a72 72 0 0 1-124 42"/><path d="M70 204v-28h28"/></g>
<text x="128" y="144" text-anchor="middle" font-family="Segoe UI,Arial,sans-serif" font-weight="800" font-size="52" fill="#fff">XML</text>
</svg>`;

const BANNER = `<!doctype html>
<html lang="uk">
<head>
<meta charset="utf-8">
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    width: 1544px;
    height: 500px;
    overflow: hidden;
    font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, Arial, sans-serif;
    color: #ffffff;
    background:
      radial-gradient(840px 520px at 88% 12%, rgba(79, 109, 255, 0.56) 0%, transparent 62%),
      radial-gradient(660px 440px at 3% 100%, rgba(20, 184, 166, 0.44) 0%, transparent 58%),
      radial-gradient(480px 320px at 54% 98%, rgba(56, 189, 248, 0.22) 0%, transparent 60%),
      linear-gradient(122deg, #090e26 0%, #101948 52%, #152266 100%);
    position: relative;
  }
  .grid {
    position: absolute;
    inset: 0;
    background-image:
      linear-gradient(rgba(255,255,255,0.045) 1px, transparent 1px),
      linear-gradient(90deg, rgba(255,255,255,0.045) 1px, transparent 1px);
    background-size: 40px 40px;
    mask-image: linear-gradient(100deg, rgba(0,0,0,0.92) 0%, rgba(0,0,0,0.38) 55%, transparent 86%);
  }
  .left {
    position: absolute;
    left: 64px;
    top: 48px;
    width: 790px;
    z-index: 3;
  }
  .top-row {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
  }
  .brand-pill {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: rgba(255,255,255,0.09);
    border: 1px solid rgba(255,255,255,0.18);
    padding: 5px 15px 5px 6px;
    border-radius: 99px;
  }
  .brand-pill img { width: 28px; height: 28px; border-radius: 7px; display: block; }
  .brand-pill span { font-size: 16px; font-weight: 700; letter-spacing: 0.01em; color: #edf2ff; }
  .trial-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 17px;
    border-radius: 99px;
    background: linear-gradient(90deg, rgba(16, 185, 129, 0.28), rgba(45, 212, 191, 0.22));
    border: 1px solid rgba(110, 231, 183, 0.62);
    color: #b5fae0;
    font-size: 16px;
    font-weight: 700;
    letter-spacing: 0.01em;
    box-shadow: 0 4px 16px rgba(16, 185, 129, 0.16);
  }
  .trial-pill .dot {
    width: 9px; height: 9px; border-radius: 50%;
    background: #34d399; box-shadow: 0 0 10px #34d399; flex-shrink: 0;
  }
  h1 {
    font-size: 56px;
    line-height: 1.09;
    font-weight: 800;
    letter-spacing: -0.022em;
    color: #ffffff;
  }
  h1 .accent {
    background: linear-gradient(90deg, #6ff3d6 0%, #5eead4 45%, #7dd3fc 100%);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
  }
  h1 .arrow { color: #5eead4; font-weight: 700; margin: 0 4px; }
  .sub {
    margin-top: 16px;
    font-size: 22px;
    line-height: 1.38;
    color: #cbd5ff;
    font-weight: 400;
    max-width: 735px;
  }
  .sub strong { color: #ffffff; font-weight: 600; }
  .chips {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 26px;
    max-width: 775px;
  }
  .chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 15px;
    border-radius: 12px;
    background: rgba(255, 255, 255, 0.09);
    border: 1px solid rgba(255, 255, 255, 0.18);
    backdrop-filter: blur(8px);
    font-size: 16.5px;
    font-weight: 600;
    color: #f1f5ff;
  }
  .chip svg { width: 18px; height: 18px; flex-shrink: 0; color: #6ff3d6; }
  .ua-flag {
    width: 20px; height: 14px; border-radius: 3px; overflow: hidden;
    flex-shrink: 0; box-shadow: 0 0 0 1px rgba(255,255,255,0.22); display: block;
  }
  .stage {
    position: absolute;
    right: 42px;
    top: 26px;
    width: 642px;
    height: 448px;
    z-index: 2;
  }
  .window {
    position: absolute;
    right: 0;
    top: 6px;
    width: 620px;
    height: 396px;
    border-radius: 16px;
    overflow: hidden;
    background: #f0f0f1;
    box-shadow: 0 32px 72px rgba(0, 0, 0, 0.58), 0 0 0 1px rgba(255, 255, 255, 0.22);
    transform: perspective(1800px) rotateY(-8.5deg) rotateX(2deg) rotate(0.7deg);
  }
  .window .bar {
    height: 28px; background: #e4e7ee; border-bottom: 1px solid #d4d8e2;
    display: flex; align-items: center; padding: 0 12px; gap: 6px;
  }
  .window .bar i { width: 10px; height: 10px; border-radius: 50%; background: #ff5f57; }
  .window .bar i:nth-child(2) { background: #febc2e; }
  .window .bar i:nth-child(3) { background: #28c840; }
  .window .bar .url { margin-left: 10px; font-size: 11px; color: #64748b; font-weight: 600; }
  .window .shot-wrap { width: 100%; height: 368px; overflow: hidden; background: #f0f0f1; position: relative; }
  .window img { width: 628px; margin-left: -4px; margin-top: -2px; display: block; }
  .window .shot-fade {
    position: absolute; left: 0; right: 0; bottom: 0; height: 80px;
    background: linear-gradient(180deg, rgba(16, 25, 72, 0) 0%, rgba(12, 18, 48, 0.35) 100%);
    pointer-events: none;
  }
  .float-row {
    position: absolute;
    left: -30px;
    right: -6px;
    bottom: 4px;
    display: flex;
    gap: 14px;
    align-items: stretch;
    z-index: 6;
  }
  .float-tg {
    flex: 1.08;
    background: rgba(11, 18, 44, 0.96);
    border: 1px solid rgba(56, 189, 248, 0.55);
    border-radius: 15px;
    padding: 13px 15px;
    box-shadow: 0 22px 44px rgba(0, 0, 0, 0.55);
  }
  .tg-head { display: flex; align-items: center; gap: 9px; margin-bottom: 9px; }
  .tg-ico {
    width: 26px; height: 26px; border-radius: 50%;
    background: linear-gradient(135deg, #2aabee, #229ed9);
    display: grid; place-items: center; flex-shrink: 0;
  }
  .tg-ico svg { width: 15px; height: 15px; fill: #fff; margin-left: -1px; }
  .tg-title { font-size: 14px; font-weight: 700; color: #ffffff; }
  .tg-time { margin-left: auto; font-size: 12px; color: #7dd3fc; font-weight: 600; }
  .tg-stats { display: flex; gap: 9px; }
  .tg-stat { flex: 1; background: rgba(255,255,255,0.075); border-radius: 9px; padding: 7px 10px; }
  .tg-stat .num { font-size: 18px; font-weight: 800; color: #6ff3d6; line-height: 1.15; }
  .tg-stat .num.amber { color: #fcd34d; }
  .tg-stat .lbl { font-size: 11.5px; color: #cbd5e1; margin-top: 2px; }
  .float-mp {
    flex: 1;
    background: linear-gradient(135deg, rgba(14, 24, 66, 0.97), rgba(24, 38, 102, 0.97));
    border: 1px solid rgba(111, 243, 214, 0.48);
    border-radius: 15px;
    padding: 13px 15px;
    box-shadow: 0 22px 44px rgba(0, 0, 0, 0.55);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
  }
  .mp-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
  .mp-label { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #a5c4ff; }
  .mp-pro { font-size: 11px; font-weight: 800; padding: 2px 8px; border-radius: 6px; background: #16a34a; color: #fff; letter-spacing: 0.04em; }
  .mp-feeds { display: flex; gap: 8px; margin-top: 8px; }
  .mp-tag {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 9px 11px; border-radius: 9px;
    background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.16);
    font-size: 13.5px; font-weight: 700; color: #fff; white-space: nowrap;
  }
  .mp-tag.grow { flex: 1; }
  .mp-tag .gdot { width: 7px; height: 7px; border-radius: 50%; background: #34d399; flex-shrink: 0; }
  .mp-sub { font-size: 11.5px; color: #9fb3e6; margin-top: 6px; }
</style>
</head>
<body>
  <div class="grid"></div>
  <div class="left">
    <div class="top-row">
      <div class="brand-pill">
        <img src="${iconPng}" alt="">
        <span>Factorial2000 Catalog Sync</span>
      </div>
      <div class="trial-pill">
        <span class="dot"></span>
        Free назавжди • 14 днів Pro без картки
      </div>
    </div>
    <h1>
      XML постачальника <span class="arrow">→</span><br>
      WooCommerce <span class="arrow">→</span> <span class="accent">Prom.ua</span>
    </h1>
    <p class="sub">
      Автоімпорт товарів, <strong>оновлення цін і залишків</strong> за розкладом та готові фіди для <strong>Prom.ua</strong> і <strong>Google Merchant</strong>.
    </p>
    <div class="chips">
      <div class="chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
        Прості й варіативні
      </div>
      <div class="chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/></svg>
        Синхронізація від 5 хв
      </div>
      <div class="chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        Автонацінка і маржа
      </div>
      <div class="chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Кілька постачальників
      </div>
      <div class="chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
        WebP / AVIF фото
      </div>
      <div class="chip">
        <svg class="ua-flag" viewBox="0 0 20 14"><rect width="20" height="7" fill="#0057b7"/><rect y="7" width="20" height="7" fill="#ffd700"/></svg>
        Українська адмінка
      </div>
    </div>
  </div>
  <div class="stage">
    <div class="window">
      <div class="bar">
        <i></i><i></i><i></i>
        <span class="url">Синхронізація каталогу — WooCommerce</span>
      </div>
      <div class="shot-wrap">
        <img src="${shotUpdate}" alt="">
        <div class="shot-fade"></div>
      </div>
    </div>
    <div class="float-row">
      <div class="float-tg">
        <div class="tg-head">
          <div class="tg-ico">
            <svg viewBox="0 0 24 24"><path d="M21.9 4.2c.3-1.2-.5-1.7-1.4-1.3L2.6 9.8c-1.2.5-1.2 1.2-.2 1.5l4.6 1.4 10.6-6.7c.5-.3 1-.1.6.2l-8.6 7.8-.3 4.8c.5 0 .7-.2 1-.5l2.3-2.2 4.8 3.5c.9.5 1.5.2 1.7-.8l2.8-14.6z"/></svg>
          </div>
          <div class="tg-title">Telegram-звіт синхронізації</div>
          <div class="tg-time">щойно</div>
        </div>
        <div class="tg-stats">
          <div class="tg-stat">
            <div class="num">1 420</div>
            <div class="lbl">товарів оновлено</div>
          </div>
          <div class="tg-stat">
            <div class="num amber">184</div>
            <div class="lbl">цін перераховано</div>
          </div>
        </div>
      </div>
      <div class="float-mp">
        <div class="mp-top">
          <span class="mp-label">Автофіди маркетплейсів</span>
          <span class="mp-pro">PRO</span>
        </div>
        <div class="mp-feeds">
          <div class="mp-tag"><span class="gdot"></span>Prom.ua</div>
          <div class="mp-tag grow"><span class="gdot"></span>Google Merchant</div>
        </div>
        <div class="mp-sub">Оновлення одразу після синхронізації</div>
      </div>
    </div>
  </div>
</body>
</html>`;

const pwPath = path.join(root, 'video', 'node_modules', 'playwright', 'index.mjs');
if (existsSync(pwPath)) {
  const { chromium } = await import(pathToFileURL(pwPath).href);
  const browser = await chromium.launch();
  async function render(html, w, h, scale, file) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: scale });
    const p = await ctx.newPage();
    const f = path.join(out, '_tmp.html');
    await writeFile(f, html, 'utf8');
    await p.goto(pathToFileURL(f).href);
    await p.waitForLoadState('load');
    await p.waitForTimeout(300);
    await p.screenshot({ path: path.join(out, file), omitBackground: false });
    await ctx.close();
  }
  await render(ICON(256), 256, 256, 1, 'icon-256x256.png');
  await render(ICON(256), 256, 256, 0.5, 'icon-128x128.png');
  await render(BANNER, 1544, 500, 1, 'banner-1544x500.png');
  await render(BANNER, 1544, 500, 0.5, 'banner-772x250.png');
  await browser.close();
} else {
  const chrome = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
  async function renderChrome(html, w, h, scale, file) {
    const f = path.join(out, '_tmp.html');
    await writeFile(f, html, 'utf8');
    execFileSync(chrome, [
      '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run',
      `--window-size=${w},${h}`,
      `--force-device-scale-factor=${scale}`,
      `--screenshot=${path.join(out, file)}`,
      pathToFileURL(f).href,
    ], { stdio: 'ignore' });
  }
  await renderChrome(ICON(256), 256, 256, 1, 'icon-256x256.png');
  await renderChrome(ICON(256), 256, 256, 0.5, 'icon-128x128.png');
  await renderChrome(BANNER, 1544, 500, 1, 'banner-1544x500.png');
  await renderChrome(BANNER, 1544, 500, 0.5, 'banner-772x250.png');
}
console.log('done');
