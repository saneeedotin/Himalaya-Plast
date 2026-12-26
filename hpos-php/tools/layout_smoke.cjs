// Run against an isolated HPOS dev server seeded with scenario_test.php and books_test.php.
// Same HPOS_TEST_PORT and HPOS_TEST_LOGIN as mobile_smoke.cjs. Only follows local GET links.
const { readFileSync, writeFileSync } = require('node:fs');
const assert = require('node:assert/strict');
const playwright = require('playwright');
const widths = [320, 360, 390, 768, 900, 901, 1024, 1100, 1101, 1150, 1151, 1280, 1281, 1440, 1680];
const engine = process.argv[2] || 'chromium';
const port = Number(process.env.HPOS_TEST_PORT);
assert(Number.isInteger(port) && port > 0 && port <= 65535);
const baseURL = 'http://127.0.0.1:' + port;
const routes = new Map();
function add(link) {
  const { origin, pathname, search } = new URL(link, baseURL);
  if (origin !== baseURL || /\/(logout|photos|original|csv|file|download|pdf|exports\/|assets\/|api\/|attachments\/)|\.(csv|xlsx|pdf)$/.test(pathname)) return;
  const pattern = pathname.replace(/[0-9a-f-]{36}/gi, ':id') + (pathname === '/books/vouchers/new' ? search : '');
  if (!routes.has(pattern)) routes.set(pattern, pathname + search);
}

function inspect() {
  const problems = new Set();
  const root = document.documentElement;
  if (root.scrollWidth > root.clientWidth + 1) problems.add('page');
  const label = el => el.localName + (el.classList.length ? '.' + [...el.classList].join('.') : '');
  for (const el of document.querySelectorAll('main *, .bare-content *, .dock, .topbar-inner, .topbar-right')) {
    if (!el.clientWidth || el.scrollWidth <= el.clientWidth + 2 ||
        el.matches('input,select,textarea,option,svg *,svg,.records thead,.plan-bar a')) continue;
    const style = getComputedStyle(el);
    if (['auto','scroll'].includes(style.overflowX) || style.textOverflow === 'ellipsis') continue;
    problems.add(label(el.parentElement) + ' > ' + label(el));
  }
  for (const value of document.querySelectorAll('.tile-value, .book-tile-value')) {
    if (value.clientHeight > parseFloat(getComputedStyle(value).lineHeight) + 1) problems.add('wrapped balance');
  }
  return [...problems];
}

async function checkIcons(page) {
  const icons = await page.locator('link[rel=icon],link[rel=apple-touch-icon]').evaluateAll(links => Promise.all(links.map(async link => {
    const image = new Image();
    image.src = link.href;
    await image.decode();
    return new URL(link.href).pathname;
  })));
  assert(icons.includes('/favicon.ico') && icons.includes('/assets/favicon.png') && icons.includes('/assets/apple-touch-icon.png'), 'Missing HPOS tab icon');
  const svg = page.locator('link[rel=icon][type="image/svg+xml"][sizes=any]');
  assert.equal(new URL(await svg.getAttribute('href'), page.url()).pathname, '/assets/brand/himalaya-plast-mark.svg');
}

async function audit(page) {
  const [email, password] = readFileSync(process.env.HPOS_TEST_LOGIN, 'utf8').trim().split(/\r?\n/);
  await page.goto('/login');
  await checkIcons(page);
  await page.fill('#email', email);
  await page.fill('#password', password);
  await page.press('#password', 'Enter');
  await page.waitForSelector('main.content');
  await checkIcons(page);
  const results = {};
  ['/', '/customers', '/suppliers', '/account', '/orders', '/orders/new', '/users/new', '/books/opening',
    '/search?q=example', '/scan/receive', '/scan/dispatch', '/receipts', '/dies', '/dispatch/new'].forEach(add);
  for (const [route, path] of routes) {
    // Load each page in compact mode so mobile.js has prepared its record cards.
    await page.setViewportSize({ width: widths[0], height: 900 });
    const response = await page.goto(path);
    assert(response.ok(), route + ' HTTP ' + response.status());
    assert(await page.locator('main').count(), route + ' did not render a page');
    const links = await page.locator('.sidebar-nav a[href],main a[href]').evaluateAll(nodes => nodes.map(a => a.href));
    links.forEach(add);
    // Exercise long, unbroken values even when the selected fixture has an empty contact field.
    await page.evaluate(() => {
      document.querySelectorAll('main details.record-group').forEach(group => { group.open = true; });
      for (const value of document.querySelectorAll('.tile-value, .book-tile-value')) {
        if (value.textContent.includes('.')) value.textContent = '1,23,45,678.00';
      }
      const profile = document.querySelector('.profile-id p.muted');
      if (profile) profile.textContent = 'accounts.department@examplemanufacturing.com';
      for (const dt of document.querySelectorAll('.facts dt')) {
        if (dt.textContent.trim() === 'Email') dt.nextElementSibling.textContent = 'accounts.department@example.com';
      }
    });
    if (route === '/customers/:id') {
      assert.equal(await page.locator('.customer-facts .contact-email dd').count(), 1);
      assert.equal(await page.locator('.customer-facts dt').filter({ hasText: /^Name$/ }).count(), 0);
    }
    const issues = {};
    for (const width of widths) {
      await page.setViewportSize({ width, height: 900 });
      const errors = await page.evaluate(inspect);
      for (const error of errors) (issues[error] ??= []).push(width);
      if (process.env.LAYOUT_DIR && route === '/customers/:id' && [390,1440].includes(width))
        await page.screenshot({path:process.env.LAYOUT_DIR + '/' + engine + width + '.png'});
    }
    results[route] = issues;
    if (Object.keys(issues).length) console.log(route, JSON.stringify(issues));
  }
  if (process.env.LAYOUT_REPORT) writeFileSync(process.env.LAYOUT_REPORT, JSON.stringify(results, null, 2));
  for (const route of ['/customers/:id', '/suppliers/:id', '/orders/:id']) {
    assert(routes.has(route), 'Seed missing for ' + route);
  }
  const failures = Object.values(results).filter(row => Object.keys(row).length);
  console.log(engine, routes.size, 'routes at', widths.length, 'widths;', failures.length, 'routes with layout issues');
  assert.equal(failures.length, 0);
}

(async () => {
  assert(['chromium', 'webkit', 'firefox'].includes(engine));
  const browser = await playwright[engine].launch();
  try {
    const page = await browser.newPage({ baseURL, viewport: { width: 390, height: 900 } });
    page.setDefaultTimeout(10000);
    await audit(page);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
