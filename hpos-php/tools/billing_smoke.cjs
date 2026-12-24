// Playwright against a disposable test installation seeded with --gst and smoke_phase4.ps1.
// Default posts and pays an unbilled receipt. Pass --customer to settle a shipment instead.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');

async function run(browser) {
  const port = Number(process.env.HPOS_TEST_PORT);
  assert(Number.isInteger(port) && port >= 1024 && port <= 65535);
  const [email, password] = readFileSync(process.env.HPOS_TEST_LOGIN,'utf8').trim().split(/\r?\n/);
  const page = await browser.newPage({baseURL:'http://127.0.0.1:'+port,viewport:{width:390,height:844}});
  page.setDefaultTimeout(8000);
  const errors = [];
  page.on('pageerror',error=>errors.push(error.message));
  await page.goto('/login');
  await page.fill('#email',email);
  await page.fill('#password',password);
  await page.press('#password','Enter');
  await page.waitForSelector('.dock',{state:'attached'});
  if (process.argv.includes('--customer')) {
    await page.goto('/collections');
    const target = page.locator('tr').filter({has:page.locator('a[href*="sales_invoice="]')}).first();
    const link = await target.locator('a[href^="/invoices/"]').getAttribute('href');
    const [total,,balance] = await target.locator('td.num').allTextContents();
    await page.goto(link);
    const facts = await page.locator('.totals dd').allTextContents();
    assert.equal(facts.at(-1),balance.replace('₹',''));
    assert.equal(facts.at(-2),total.replace('₹',''));
    await page.goto(link+'/print');
    const print = await page.innerText('.paper');
    assert.match(print,/TAX INVOICE/);
    assert.match(print,/SGST|IGST/);
    assert(print.includes(facts.at(-2)));
    await page.goto('/books/reports/gst?tab=sales');
    const register = page.locator('tbody tr').filter({has:page.locator('a[href="'+link+'"]')});
    assert.equal(await register.locator('td').last().textContent(),facts.at(-2));
    console.log('Collections, issued invoice, print and GST register totals agree.');
    await page.goto(link);
    await page.getByRole('link',{name:'Record payment'}).click();
    assert.equal(await page.inputValue('[name=sales_invoice_id]'),link.split('/').pop());
    assert.equal(Number(await page.inputValue('[name=amount]')),Number(facts.at(-1).replaceAll(',','')));
    await page.getByRole('button',{name:'Save payment'}).click();
    await page.waitForURL(url=>!url.pathname.endsWith('/new'));
    await page.goto(link);
    assert.match(await page.locator('h1').innerText(),/\bpaid\b/i);
    await page.goto('/collections');
    const settled = page.locator('tr').filter({has:page.locator('a[href="'+link+'"]')});
    assert.equal(await settled.locator('td.num').last().textContent(),'₹0.00');
    assert.deepEqual(errors,[]);
    console.log('Customer payment prefilled and zero balance confirmed in collections.');
    return;
  }
  await page.goto('/purchase-invoices/new');
  const receipt = await page.locator('[name=receipt] option:not([value=""])').first().getAttribute('value');
  assert(receipt);
  await page.goto('/purchase-invoices/new?receipt='+receipt);
  const supplier = await page.inputValue('[name=supplier_id]');
  const qty = page.locator('input[name="qty[]"]').first();
  const original = await qty.inputValue();
  assert(supplier && Number(original)>0);
  const issue = async () => {
    const [res]=await Promise.all([page.waitForResponse(r=>r.request().method()==='POST' && r.url().endsWith('/purchase-invoices')),page.getByRole('button',{name:'Save and post'}).click()]);
    return res.status();
  };
  const over = String(Number(original)+1);
  await qty.fill(over);
  assert.equal(await issue(),422);
  await page.waitForSelector('.alert-error');
  assert.equal(await qty.inputValue(),over);
  assert.equal(await page.inputValue('[name=supplier_id]'),supplier);
  await qty.fill(original);
  assert.equal(await issue(),303);
  await page.waitForURL(/\/purchase-invoices\/[0-9a-f-]{36}$/);
  const bill = page.url();
  assert.equal(await page.locator('a[href="/receipts/'+receipt+'"]').count(),1);
  assert.equal(await page.locator('main a[href^="/purchase-orders/"]').count(),1);
  console.log('Invalid quantities retained. Corrected bill posted with receipt and PO links.');
  await page.getByRole('link',{name:'Record payment'}).click();
  assert.equal(await page.inputValue('[name=party_id]'),supplier);
  assert.equal(await page.inputValue('[name=purchase_invoice_id]'),bill.split('/').pop());
  assert(Number(await page.inputValue('[name=amount]'))>0);
  await page.getByRole('button',{name:'Save payment'}).click();
  await page.waitForURL(url=>!url.pathname.endsWith('/new'));
  await page.goto(bill);
  assert.match(await page.locator('h1').innerText(),/\bpaid\b/i);
  assert.deepEqual(errors,[]);
  console.log('Payment prefilled, posted, and bill marked paid on mobile.');
}
(async()=>{const browser=await chromium.launch();try{await run(browser);}finally{await browser.close();}})().catch(error=>{console.error(error);process.exitCode=1;});
