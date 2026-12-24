// Use a disposable --gst scenario database on loopback with HPOS_TEST_LOGIN, HPOS_TEST_PORT.
// Simulates a quotation marked sent locally. No message leaves HPOS.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright');

async function run(browser) {
  const port = Number(process.env.HPOS_TEST_PORT);
  assert(Number.isInteger(port) && port >= 1024 && port <= 65535);
  const page = await browser.newPage({baseURL:'http://127.0.0.1:'+port,viewport:{width:1366,height:900}});
  const errors = [];
  page.on('pageerror', err => errors.push(err.message));
  page.setDefaultTimeout(8000);
  const [email,password] = readFileSync(process.env.HPOS_TEST_LOGIN,'utf8').trim().split(/\r?\n/);
  const click = async name => {
    const action = page.getByRole('button',{name,exact:true});
    await Promise.all([page.waitForEvent('domcontentloaded'), action.click()]);
    const message=await page.locator('main .alert-error').allTextContents();
    assert.deepEqual(message,[],name+' '+message.join(' '));
  };
  await page.goto('/login');
  await page.fill('#email',email);
  await page.fill('#password',password);
  await page.press('#password','Enter');
  await page.waitForSelector('.dock',{state:'attached'});
  // A completed trial may leave every existing machine busy.
  await page.goto('/workstations/new');
  await page.fill('#f_code','TRIAL-'+Date.now());
  await page.fill('#f_name','Scheduling trial');
  await page.fill('#f_hourly_rate','450');
  await click('Save');
  await page.goto('/enquiries/new');
  const customer = await page.locator('#f_customer_id option').allTextContents();
  const party = customer.find(name=>/^Test Customer [A-F0-9]{6}$/.test(name.trim()));
  assert(party,'Missing scenario customer');
  const tag = party.trim().split(' ').pop();
  const reference = 'Browser-'+Date.now();
  const day = offset => new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Kolkata',year:'numeric',month:'2-digit',day:'2-digit'}).format(Date.now()+offset*86400000);
  await page.selectOption('#f_customer_id',{label:party});
  await page.fill('#f_contact','Local trial');
  await page.selectOption('#f_channel','Phone');
  await page.fill('#f_requirement',reference);
  await page.fill('#f_metres','10');
  await page.fill('#f_requested_date',day(10));
  await click('Save and prepare quotation');
  const product = page.locator('[name="item_id[]"]');
  assert.equal(await page.inputValue('[name="specification[]"]'),reference);
  assert.equal(await page.inputValue('[name="qty[]"]'),'10');
  assert.equal(await page.inputValue('#f_delivery_date'),day(10));
  assert.match(await page.inputValue('#f_terms'),/Payment/);
  const name=(await product.locator('option').allTextContents()).find(s=>s.includes('FG-'+tag+' '));
  assert(name,'Missing scenario product');
  await product.selectOption({label:name});
  await page.fill('[name="rate[]"]','40');
  await page.fill('#f_valid_until',day(5));
  await click('Save quotation');
  await click('Mark as sent');
  await page.fill('#f_reference',reference);
  await page.fill('#f_po_date',day(0));
  await page.check('[name="verified"]');
  await click('Submit PO for owner approval');
  assert.match(await page.innerText('main'),/400\.00/);
  await click('Approve PO');
  await page.getByText('Plan order and check materials',{exact:true}).click();
  await page.waitForSelector('select[name^="machine"]');
  if (await page.getByText('Save plan and release to production',{exact:true}).count()) {
    assert.deepEqual(await page.locator('main :invalid').evaluateAll(fields=>fields.map(field=>field.name)),[]);
    await click('Save plan and release to production');
    assert.match(await page.innerText('main'),/Job cards/);
    console.log('Release created job cards');
  } else {
    assert.match(await page.innerText('main'),/[1-9]\d* materials short/);
    await click('Save plan and check materials');
    assert.equal(await page.getByText('Release to production',{exact:true}).count(),0);
    console.log('Shortage prevented production release');
  }
  console.log('Enquiry, quotation prefill, PO, approval and scheduling passed');
  for(const area of ['production','quality','dispatch']) {
    const res=await page.goto('/reports/'+area);
    assert.equal(res.status(),200);
    const [download]=await Promise.all([page.waitForEvent('download'),page.getByText('Download CSV').click()]);
    assert.match(download.suggestedFilename(),new RegExp('^'+area+'_'));
    assert(readFileSync(await download.path(),'utf8').trim().split(/\r?\n/).length>1);
  }
  console.log('Three factory reports and CSV downloads passed');
  assert.deepEqual(errors,[]);
}
(async()=>{
  const browser=await chromium.launch();
  try { await run(browser); } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
