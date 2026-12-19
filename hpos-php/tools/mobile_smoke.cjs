// Run with Playwright installed, HPOS_TEST_LOGIN pointing at the two-line
// local smoke fixture and HPOS_TEST_PORT set to the seeded development server.
const { readFileSync } = require('node:fs');
const assert = require('node:assert/strict');
const playwright = require('playwright');

async function check(page) {
  const [email, password] = readFileSync(process.env.HPOS_TEST_LOGIN, 'utf8').trim().split(/\r?\n/);
  const failures = [];
  page.on('pageerror', error => failures.push(error.message));
  await page.goto('/');
  await page.fill('#email', email);
  await page.fill('#password', password);
  await page.press('#password', 'Enter');
  await page.waitForSelector('.dock');

  const links = await page.locator('.sidebar-nav a').evaluateAll(nodes => nodes.map(a => a.pathname + a.search));
  const paths = new Set([...links, '/orders/new', '/quality/new', '/books/opening']);
  const sizes = [[320,640], [390,844], [812,375], [768,1024], [1024,768], [1440,900]];
  for (const path of paths) {
    const response = await page.goto(path);
    assert(response.ok(), path + ' HTTP ' + response.status());
    await page.waitForSelector('main.content');
    for (const [width, height] of sizes) {
      await page.setViewportSize({ width, height });
      const problem = await page.evaluate(() => {
        const root = document.documentElement;
        if (root.scrollWidth > root.clientWidth + 1) return 'overflow';
        for (const row of document.querySelectorAll('.records tbody tr,.order-register tbody tr,.dock')) {
          if (row.clientWidth && row.scrollWidth > row.clientWidth + 2) return 'clipped row';
        }
        return '';
      });
      if (problem) failures.push([path, width, problem].join(' '));
    }
    await page.setViewportSize({width: 320, height: 640});
  }

  await page.goto('/orders');
  await page.tap('.menu-toggle');
  await page.tap('.menu-close');
  assert.equal(await page.locator('.main').evaluate(el => el.inert), false);
  await page.tap('.filter-toggle');
  assert.equal(await page.getAttribute('.filter-toggle', 'aria-expanded'), 'true');
  await page.tap('.tabs a[href*="CONFIRMED"]');
  await page.waitForURL('**/orders?status=CONFIRMED');
  await page.goto('/orders/new');
  await page.tap('[data-add-row]');
  assert.equal(await page.locator('.order-line').count(), 2);
  await page.locator('[data-remove-row]').last().tap();
  assert.equal(await page.locator('.order-line').count(), 1);
  await page.fill('textarea', 'Local preview');
  await page.setViewportSize({width: 320, height: 400});
  await page.waitForFunction(() => {
    const field = document.querySelector('textarea').getBoundingClientRect();
    return field.bottom <= document.querySelector('.dock').getBoundingClientRect().top &&
      field.top >= document.querySelector('.topbar').getBoundingClientRect().bottom;
  });
  assert.deepEqual(failures, []);
  console.log(paths.size + ' pages at ' + sizes.length + ' sizes and touch checks passed');
}

(async () => {
  const engine = process.argv[2] || 'chromium';
  assert(['chromium', 'webkit'].includes(engine));
  const port = Number(process.env.HPOS_TEST_PORT);
  assert(Number.isInteger(port) && port > 0 && port <= 65535);
  const browser = await playwright[engine].launch();
  try {
    const page = await browser.newPage({
      baseURL: 'http://127.0.0.1:' + port,
      viewport: {width: 320, height: 640}, isMobile: true, hasTouch: true
    });
    page.setDefaultTimeout(8000);
    await check(page);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
