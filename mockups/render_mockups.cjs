
const { chromium } = require('C:\\work\\.tmp\\browser-tools\\node_modules\\playwright-core');
const path = require('path');
(async () => {
  const names = process.argv.slice(2);
  const root = 'C:\\work\\astro-site\\mockups';
  const browser = await chromium.launch({
    executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    headless: true,
    args: ['--no-sandbox','--disable-gpu','--allow-file-access-from-files','--font-render-hinting=none','--force-color-profile=srgb']
  });
  for (const name of names) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1.5 });
    await page.goto('file://' + path.join(root, name + '.html'), { waitUntil: 'networkidle' });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(800);
    const out = path.join(root, name + '.png');
    await page.screenshot({ path: out, fullPage: true });
    const dims = await page.evaluate(() => ({w: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight}));
    console.log(name, dims);
    await page.close();
  }
  await browser.close();
})();
