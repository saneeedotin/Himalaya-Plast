// Start a loopback HPOS server on the same *_test DB as scenario_test.php --carton-browser.
// Set HPOS_TEST_PORT and HPOS_TEST_LOGIN, then pass the printed job and order IDs.
const {readFileSync} = require('node:fs');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');

async function check(browser) {
  const [job, order] = process.argv.slice(2);
  const port = Number(process.env.HPOS_TEST_PORT);
  assert(Number.isInteger(port) && port > 0 && port <= 65535);
  for (const id of [job, order]) assert.match(id, /^[0-9a-f-]{36}$/);
  const page = await browser.newPage({
    baseURL: 'http://127.0.0.1:' + port,
    viewport: {width:390,height:844}, isMobile:true, hasTouch:true
  });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  page.setDefaultTimeout(8000);
  const [email,password] = readFileSync(process.env.HPOS_TEST_LOGIN, 'utf8').trim().split(/\r?\n/);
  await page.goto('/login');
  await page.fill('#email',email);
  await page.fill('#password',password);
  await page.press('#password','Enter');
  await page.waitForSelector('.dock');
  const path = '/job-cards/' + job + '/run';
  await page.goto(path + '#cartons');
  const form = page.locator('[data-add-carton]');
  const serial = form.locator('[name=printed]');
  const metres = form.locator('[name=metres]');
  const weight = form.locator('[name=weight]');
  const add = form.locator('button');
  const message = page.locator('[data-carton-message]');
  const checkLayout = async () => assert(await page.evaluate(() =>
    document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
  await checkLayout();
  assert.equal(await serial.inputValue(),'R-38');
  assert.equal(await metres.inputValue(),'150');
  assert.equal(await weight.inputValue(),'5.205');
  const navigation = await page.evaluate(() => performance.timeOrigin);
  await add.tap();
  await message.filter({hasText:'R-38 saved'}).waitFor();
  assert.equal(await page.evaluate(() => performance.timeOrigin), navigation);
  assert.equal(await metres.inputValue(),'50');
  assert.equal(await weight.inputValue(),'');
  assert.equal(await serial.inputValue(),'R-39');
  await weight.fill('1.735');
  await serial.fill('R-38');
  await add.tap();
  await message.filter({hasText:'already recorded'}).waitFor();
  await serial.fill('R-39');
  await add.tap();
  await message.filter({hasText:'4 cartons · 0 m remaining'}).waitFor();
  assert.equal(await page.evaluate(() => performance.timeOrigin), navigation);
  assert(await add.isDisabled());
  assert(await form.isHidden());
  await page.locator('[data-refresh-cartons]').tap();
  const row = page.locator('#cartons .run-line').filter({hasText:'R-39'});
  await row.locator('summary').tap();
  await row.locator('[name=reason]').fill('Reweighed short carton');
  page.once('dialog', dialog => dialog.accept());
  await row.getByRole('button',{name:'Void carton'}).tap();
  await form.waitFor();
  assert.equal(await metres.inputValue(),'50');
  await weight.fill('1.764');
  await add.tap();
  await message.filter({hasText:'4 cartons · 0 m remaining'}).waitFor();
  await page.goto('/packing/' + order);
  await checkLayout();
  assert.equal(await page.locator('[name=count]').inputValue(),'4');
  assert.equal(await page.locator('[data-verify-carton]').count(),0);
  await page.locator('#register summary').first().tap();
  assert.equal(await page.locator('[data-printed="R-39"]').count(),1);
  assert.match(await page.locator('[data-printed="R-39"]').innerText(),/1\.764/);
  assert.deepEqual(errors,[]);
  console.log('Mobile carton defaults, in-place save, duplicate, short carton, correction, and automatic packing passed.');
}

(async () => {
  const browser = await chromium.launch();
  try { await check(browser); } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exitCode = 1;});
