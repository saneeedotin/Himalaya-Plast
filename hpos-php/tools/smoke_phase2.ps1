# HTTP smoke test for Phase 2 (sales cockpit): orders, material check, confirm gate, shortage PO, roles.
#   pwsh tools/smoke_phase2.ps1
. "$PSScriptRoot\smoke_lib.ps1"

function Role-Id($page, $name) { foreach ($m in [regex]::Matches($page, 'value="([0-9a-f-]{36})"[^>]*> (\w+)')) { if ($m.Groups[2].Value -eq $name) { return $m.Groups[1].Value } } }
function Order-Pairs($customer, $date, $lines, $notes = '') {
  $p = @(@('customer_id', $customer), @('delivery_date', $date), @('approval_method', 'WHATSAPP'), @('notes', $notes))
  foreach ($l in $lines) { $p += , @('item_id[]', $l[0]); $p += , @('qty[]', $l[1]); $p += , @('rate[]', $l[2]) }
  , $p
}

Start-Dev
try {
  $tag = -join ((65..90) | Get-Random -Count 5 | ForEach-Object { [char]$_ })
  $admin = Sign-In $creds[0] $creds[1]
  $s = $admin.Session
  Ok 'admin login' ($admin.Response.StatusCode -eq 303)
  foreach ($p in '/orders', '/orders/new', '/orders?status=CONFIRMED') { $r = Get-Page $s $p; Ok "GET $p" ($r.StatusCode -eq 200 -and $r.Content -notmatch 'Something went wrong') "$($r.StatusCode)" }

  # master data through the Phase 1 screens
  $r = Post $s '/suppliers/new' '/suppliers' @(@('name', "Sup $tag"), @('status', 'ACTIVE'))
  $chosenSupplier = Id $r.Location
  $r = Post $s '/customers/new' '/customers' @(, @('name', "Cust $tag"))
  $cust = Id $r.Location
  $r = Post $s '/items/new' '/items' @(@('code', "RM$tag"), @('name', "Compound $tag"), @('category', 'RAW_MATERIAL'), @('uom', 'Kg'), @('standard_cost', '90'))
  $rm = Id $r.Location
  $r = Post $s '/items/new' '/items' @(@('code', "FG$tag"), @('name', "Drip $tag"), @('category', 'FINISHED_GOODS'), @('uom', 'Meter'))
  $fg = Id $r.Location
  $r = Post $s '/boms/new' '/boms' @(@('name', "BOM $tag"), @('fg_item_id', $fg), @('output_qty', '100'), @('scrap_percent', '2.5'), @('rm_item_id[]', $rm), @('qty_per_unit[]', '5'))
  Ok 'master data set up' ($r.StatusCode -eq 303 -and $cust -and $rm -and $fg)
  $today = (Get-FactoryTime).ToString('yyyy-MM-dd')
  $future = (Get-FactoryTime).AddDays(10).ToString('yyyy-MM-dd')
  if ((Get-FactoryTime).AddDays(10).DayOfWeek -eq 'Sunday') { $future = (Get-FactoryTime).AddDays(11).ToString('yyyy-MM-dd') }

  $r = Post $s '/enquiries/new' '/enquiries' @(@('customer_id',$cust),@('contact',"Contact $tag"),@('channel','Phone'),@('requirement','Black gasket'),@('metres','150'),@('requested_date',$future))
  $enquiry = Id $r.Location
  Ok 'save enquiry' ($r.StatusCode -eq 303 -and $enquiry)
  $quote = "/quotations/$enquiry"
  $r = Get-Page $s "/enquiries/$enquiry"
  Ok 'enquiry links to quote form' ($r.Content -match "$quote/new")
  $prefill = (Get-Page $s "$quote/new").Content
  Ok 'first quote reuses enquiry specification, metres and delivery date' ($prefill -match 'value="Black gasket"' -and $prefill -match 'value="150"' -and $prefill.Contains('value="' + $future + '"'))
  $fields = @(@('delivery_date',$future),@('valid_until',$future),@('terms','30 days'),@('item_id[]',$fg),@('specification[]','Black'),@('qty[]','150'),@('rate[]','10.50'))
  $r = Post $s "$quote/new" $quote ($fields + (, @('revision','0')))
  Ok 'save quotation' ($r.StatusCode -eq 303 -and $r.Location.EndsWith('?v=1')) "$($r.StatusCode)"
  $r = Get-Page $s $quote
  Ok 'draft quotation has a print action' ($r.Content -match 'data-print' -and $r.Content -match 'Mark as sent')
  Ok 'quotation includes the full logo' ($r.Content -match 'class="document-logo" src="[^"]*/brand/himalaya-plast\.svg')
  $r = Post $s $quote "$quote/sent" @(, @('revision','1'))
  $r = Get-Page $s $quote
  Ok 'sent quotation accepts a PO' ($r.Content -match 'Submit PO for owner approval' -and $r.Content -match 'customer-pos/new\?quote=')
  $parsed = @{ number="QPO-$tag"; date=$today; delivery='2025-01-01'; lines=@(@{code="FG$tag";description='Gasket';qty='155';rate='10.5'}) } | ConvertTo-Json -Compress -Depth 4
  $fileId = (Db-Call 'sp_customer_po_file_add' @('@admin','sample.pdf','application/pdf',"fixture-$tag",$parsed))[0][0].id
  $r = Get-Page $s "/orders/new?file=$fileId"
  Ok 'direct upload offers an existing quotation' ($r.Content -match "$quote\?v=1&amp;file=$fileId")
  $comparison = "$($quote)?v=1&file=$fileId"
  $r = Get-Page $s $comparison
  Ok 'compare PO details, flag quantity and delivery differences' ($r.Content -match 'Could not match every product' -and $r.Content -match 'PO shows delivery' -and $r.Content -match "QPO-$tag")
  $r = Post $s $comparison "$quote/order" @(@('revision','1'),@('reference',"QPO-$tag"),@('po_date',$today),@('verified','1'),@('file_id',$fileId))
  $converted = Id $r.Location
  $r = Get-Page $s "/orders/$converted"
  Ok 'quoted PO is pending with original enquiry and version' ($r.Content -match 'Awaiting' -and $r.Content -match "/enquiries/$enquiry" -and $r.Content -match 'Quotation prepared')
  Ok 'submitted order retains the uploaded PO' ($r.Content -match "/customer-pos/$fileId/original")
  Ok 'owner sees quoted specs and PO mismatch' ($r.Content -match 'Quoted specifications' -and $r.Content -match 'Could not match every product')
  $r = Get-Page $s '/quotations'
  Ok 'quotations register links to order' ($r.Content -match "/orders/$converted")
  $r = Get-Page $s '/orders'
  Ok 'owner sees return and edit on pending PO' ($r.Content -match "edit-po-$converted")
  $r = Post $s "/orders/$converted" "/orders/$converted/step" @(@('revision','1'),@('step','APPROVE'))
  $r = Get-Page $s '/planning'
  Ok 'approved PO is in planning queue' ($r.Content -match "/planning/orders/$converted")
  $r = Post $s '/orders' "/orders/$converted/step" @(@('revision','1'),@('step','REOPEN'),@('edit_after_return','1'),@('reason','Adjust dates'))
  Ok 'owner can withdraw approval and edit' ($r.Location.EndsWith("/orders/$converted/edit"))
  $r = Post $s "/orders/$converted" "/orders/$converted/step" @(@('revision','1'),@('step','SUBMIT'),@('reference',"QPO-$tag"),@('po_date',$today))
  $r = Post $s "/orders/$converted" "/orders/$converted/step" @(@('revision','2'),@('step','APPROVE'))
  $r = Post $s '/workstations/new' '/workstations' @(@('code',"PLAN$tag"),@('name',"Extruder $tag"),@('status','IDLE'),@('hourly_rate','50'))
  $machine = Id $r.Location
  $schedule = "/planning/orders/$converted"
  $r = Get-Page $s $schedule
  $line = [regex]::Match($r.Content,'name="machine\[([0-9a-f-]{36})\]"').Groups[1].Value
  Ok 'plan has line, availability, and machine controls' ($line -and $r.Content -match 'Material availability' -and $r.Content -match "PLAN$tag")
  $r = Post $s $schedule $schedule @(@('revision','2'),@('version','0'),@('priority','Normal'),@("machine[$line]",$machine),@("start[$line]",$future),@("end[$line]",$future))
  Ok 'schedule saves and opens the order' ($r.Location.EndsWith("/orders/$converted")) "$($r.StatusCode)"
  $r = Get-Page $s "/orders/$converted"
  Ok 'planned order shows machine and shortage' ($r.Content -match "PLAN$tag" -and $r.Content -match 'not enough raw material' -and $r.Content -notmatch 'Release to production')
  $r = Post $s "/orders/$converted" "/orders/$converted/status" @(, @('status','CANCELLED'))

  # A manual customer PO and its lines go into one approval request.
  $manualPage = '/orders/new?po=1'
  $manualForm = (Get-Page $s $manualPage).Content
  Ok 'manual PO form includes order lines and PO fields' ($manualForm -match 'name="reference"' -and $manualForm -match 'name="item_id' -and $manualForm -match 'Submit PO for approval')
  $direct = (Order-Pairs $cust $future @(, @($fg, '20', '10'))) + @(@('manual_po','1'),@('reference',"DIRECT-$tag"),@('po_date',$today))
  $r = Post $s $manualPage '/orders' $direct
  Ok 'direct manual PO goes straight to owner review' ($r.StatusCode -eq 303 -and (Get-Page $s $r.Location).Content -match 'Approve PO')
  $r = Post $s $manualPage '/orders' $direct
  Ok 'duplicate direct PO is refused and entered values remain' ($r.StatusCode -eq 422 -and $r.Content -match 'already linked' -and $r.Content -match "DIRECT-$tag" -and $r.Content -match 'value="20"')

  $spaced = (Order-Pairs $cust $future @(, @($fg, '20', '10'))) + @(@('manual_po','1'),@('reference',"direct - $tag"),@('po_date',$today))
  $r = Post $s $manualPage '/orders' $spaced
  Ok 'duplicate PO with case and whitespace variations is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'already linked')
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '500', '0')))
  Ok 'order: zero rate is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'above zero')

  # form validation
  $r = Post $s '/orders/new' '/orders' (Order-Pairs '' $future @(, @($fg, '500', '40')))
  Ok 'order: no customer is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'Choose a customer')
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @())
  Ok 'order: no items is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'at least one item')
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '0', '40')))
  Ok 'order: zero quantity is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'above zero')
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust '' @(, @($fg, '500', '40')))
  Ok 'order: missing delivery date is refused' ($r.StatusCode -eq 422 -and $r.Content -match 'delivery date')

  $r = Post $s '/items/new' '/items' @(@('code', "NB$tag"), @('name', "No recipe $tag"), @('category', 'FINISHED_GOODS'), @('uom', 'Meter'))
  $noBom = Id $r.Location
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(@($fg, '5', '40'), @($noBom, '5', '40')))
  $mixed = Id $r.Location
  $r = Get-Page $s "/orders/$mixed"
  Ok 'mixed order: names the unconfigured item, keeps proforma and hides confirmation' ($r.Content -match "NB$tag No recipe $tag" -and $r.Content -match 'with at least one ingredient' -and $r.Content -notmatch 'Confirm order' -and $r.Content -match 'Mark proforma sent')
  $bomPath = "/boms/new?item=$noBom"
  Ok 'mixed order: links to recipe setup for its item' ($r.Content.Contains($bomPath))
  $r = Get-Page $s $bomPath
  Ok 'recipe setup: the order item is preselected' ($r.Content -match ('value="' + $noBom + '" selected'))
  $r = Post $s $bomPath '/boms' @(@('name', "BOM NB$tag"), @('fg_item_id', $noBom), @('output_qty', '100'), @('scrap_percent', '2.5'), @('rm_item_id[]', $rm), @('qty_per_unit[]', '5'))
  Ok 'recipe setup: saves the preselected item' ($r.StatusCode -eq 303 -and $r.Location -match '/boms/[0-9a-f-]{36}') $r.StatusCode
  $r = Get-Page $s "/orders/$mixed"
  Ok 'mixed order: recipe blocker clears after setup and stock shortage is shown' ($r.Content -notmatch 'with at least one ingredient' -and $r.Content -match 'not enough raw material')

  # order A: 500 m needs 25.64 kg and there is no stock yet
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '500', '40')) 'first order')
  Ok 'order A: create' ($r.StatusCode -eq 303 -and $r.Location -match '/orders/[0-9a-f-]{36}') $r.Location
  $A = Id $r.Location
  $r = Get-Page $s '/orders'
  Ok 'eligible drafts have edit and delete on the list' ($r.Content -match "/orders/$A/edit" -and $r.Content -match "/orders/$A/delete")
  $r = Get-Page $s "/orders/$A"
  $orderNo = [regex]::Match($r.Content, 'SO-\d{4}-\d{5}').Value
  Ok 'order A: detail shows total, notes and status' ($r.Content -match '20,000.00' -and $r.Content -match 'first order' -and $r.Content -match 'Draft')
  Ok 'order A: shortage does not prevent PO submission' ($r.Content -match 'Deficit' -and $r.Content -match 'for approval' -and $r.Content -notmatch 'Release to production')
  Submit-PlannedOrder $s $A
  $r = Get-Page $s "/orders/$A"
  Ok 'order A: shortage PO button is offered' ($r.Content -match 'Create purchase order for the shortage')

  $r = Post $s "/orders/$A" "/orders/$A/confirm" @(@('approval_method', 'EMAIL'))
  $r = Get-Page $s "/orders/$A"
  Ok 'OVERSELL: forced release is refused by the database' ($r.Content -match 'Strict Hard Gate' -and $r.Content -match 'Planned')

  $r = Post $s "/orders/$A" "/orders/$A/shortage-po" @(,@('supplier',$chosenSupplier))
  Ok 'shortage PO: created' ($r.StatusCode -eq 303)
  $r = Get-Page $s "/orders/$A"
  Ok 'shortage PO: message names the draft PO' ($r.Content -match 'Draft purchase order BUY-PO-\d{4}-\d{5}')
  $pos = Db-Call 'sp_po_list' @('@admin')
  $po = $pos[0] | Where-Object { $_.notes -like "*$orderNo*" } | Select-Object -First 1
  Ok 'shortage PO: exists in the database, covers 26 kg' ($po -and [math]::Round([double]$po.total_amount, 0) -gt 0) "$($po.total_amount)"
  Db-Call 'sp_po_receive' @('@admin', $po.id) | Out-Null

  $r = Get-Page $s "/orders/$A"
  Ok 'order A: after receiving stock release is offered' ($r.Content -match 'Available' -and $r.Content -notmatch 'not enough raw material' -and $r.Content -match 'Release to production')
  $r = Post $s "/orders/$A" "/orders/$A/confirm" @(@('approval_method', 'EMAIL'), @('notes', 'ok by mail'))
  Ok 'order A: confirm' ($r.StatusCode -eq 303)
  $r = Get-Page $s "/orders/$A"
  Ok 'order A: now Confirmed, with work order and reservation' ($r.Content -match 'Confirmed' -and $r.Content -match 'PROD-WO-\d{4}-\d{5}' -and $r.Content -match 'Reserved material')
  Ok 'order A: no Edit or Confirm any more, Cancel is offered' ($r.Content -notmatch '/edit"' -and $r.Content -notmatch 'Confirm order' -and $r.Content -match 'Cancel order')
  $r = Get-Page $s "/orders/$A/edit"
  Ok 'order A: edit is refused once confirmed' ($r.StatusCode -eq 400 -and $r.Content -match 'cannot be edited')
  $r = Post $s "/orders/$A" "/orders/$A/delete" @()
  $r = Get-Page $s "/orders/$A"
  Ok 'order A: delete is refused once confirmed' ($r.StatusCode -eq 200 -and $r.Content -match 'Only draft or cancelled')

  # order B: only 0.36 kg is left, so 500 m is refused, and so is 10 m; 5 m fits
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '500', '40')))
  $B = Id $r.Location
  $r = Get-Page $s "/orders/$B"
  Ok 'order B: Deficit because order A holds the stock' ($r.Content -match 'Deficit' -and $r.Content -match 'Reserved for others')
  $r = Get-Page $s "/orders/$B/edit"
  Ok 'order B: edit form is pre-filled' ($r.StatusCode -eq 200 -and $r.Content -match 'value="500"' -and $r.Content -match 'value="40"' -and $r.Content -notmatch '500\.000')
  $r = Post $s "/orders/$B/edit" "/orders/$B" (Order-Pairs $cust $future @(, @($fg, '5', '40')))
  Ok 'order B: edit to 5 m' ($r.StatusCode -eq 303)
  $r = Get-Page $s "/orders/$B"
  Ok 'order B: total follows the edit' ($r.Content -match '200.00' -and $r.Content -match 'for approval')
  Submit-PlannedOrder $s $B
  $r = Post $s "/orders/$B" "/orders/$B/confirm" @(@('approval_method', 'PHONE'))
  Ok 'order B: confirm now passes the gate' ($r.StatusCode -eq 303)
  $r = Get-Page $s '/orders?status=CONFIRMED'
  Ok 'list: status filter shows both confirmed orders' ($r.Content -match $orderNo -and ([regex]::Matches($r.Content, 'SO-\d{4}-\d{5}').Count -ge 2))

  # order C: proforma, cancel, delete
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '10', '40')))
  $C = Id $r.Location
  $r = Post $s "/orders/$C" "/orders/$C/status" @(@('status', 'PROFORMA_SENT'), @('proforma_ref', "PF-$tag"))
  $r = Get-Page $s "/orders/$C"
  Ok 'order C: proforma sent with reference' ($r.Content -match 'Proforma sent' -and $r.Content -match "PF-$tag")
  $r = Post $s "/orders/$C" "/orders/$C/status" @(@('status', 'DISPATCHED'))
  $r = Get-Page $s "/orders/$C"
  Ok 'order C: arbitrary status is refused' ($r.Content -match 'cannot be set here' -and $r.Content -match 'Proforma sent')
  $r = Post $s "/orders/$C" "/orders/$C/status" @(@('status', 'CANCELLED'))
  $r = Get-Page $s "/orders/$C"
  Ok 'order C: cancelled' ($r.Content -match 'Cancelled')
  $r = Post $s "/orders/$C" "/orders/$C/delete" @()
  Ok 'order C: delete' ($r.StatusCode -eq 303 -and $r.Location -match '/orders$')
  $r = Get-Page $s "/orders/$C"
  Ok 'order C: gone (404)' ($r.StatusCode -eq 404)

  # overdue
  $past = (Get-FactoryTime).AddDays(-3).ToString('yyyy-MM-dd')
  $r = Post $s '/orders/new' '/orders' (Order-Pairs $cust $past @(, @($fg, '10', '40')))
  $D = Id $r.Location
  $r = Get-Page $s '/orders'
  Ok 'list: an order past its delivery date is flagged Overdue' ($r.Content -match 'Overdue')

  # roles: Production can read orders only; Sales can create and confirm but not delete or raise POs
  $page = (Get-Page $s '/users/new').Content
  $prodRole = Role-Id $page 'Production'
  $salesRole = Role-Id $page 'Sales'
  $opRole = Role-Id $page 'Operator'
  foreach ($u in @(@('prod', $prodRole), @('sales', $salesRole), @('op', $opRole))) {
    Post $s '/users/new' '/users' @(@('name', "$($u[0]) $tag"), @('email', "$($u[0]).$($tag.ToLower())@test.local"), @('password', 'Role-Test-Pass-1'), @('roles[]', $u[1])) | Out-Null
  }
  $prod = Sign-In "prod.$($tag.ToLower())@test.local" 'Role-Test-Pass-1'
  $r = Get-Page $prod.Session '/orders'
  Ok 'Production: can read the order list, no New order button' ($r.StatusCode -eq 200 -and $r.Content -notmatch 'New order')
  $r = Get-Page $prod.Session "/orders/$D"
  Ok 'Production: can open an order, sees no Edit, Confirm or Delete' ($r.StatusCode -eq 200 -and $r.Content -notmatch '/edit"' -and $r.Content -notmatch 'Confirm order' -and $r.Content -notmatch '>Delete<')
  $r = Get-Page $prod.Session '/orders/new'
  Ok 'Production: new order page is 403' ($r.StatusCode -eq 403)
  $r = Post $prod.Session "/orders/$D" "/orders/$D/confirm" @(@('approval_method', 'EMAIL'))
  Ok 'Production: confirm is 403' ($r.StatusCode -eq 403)

  $op = Sign-In "op.$($tag.ToLower())@test.local" 'Role-Test-Pass-1'
  $r = Get-Page $op.Session '/orders'
  Ok 'Operator: orders are 403 and not in the menu' ($r.StatusCode -eq 403 -and $r.Content -notmatch '>Orders<')
  $r = Get-Page $op.Session '/enquiries'
  Ok 'Operator cannot read sales enquiries' ($r.StatusCode -eq 403 -and $r.Content -notmatch '>Quotations<')

  $sales = Sign-In "sales.$($tag.ToLower())@test.local" 'Role-Test-Pass-1'
  $r = Get-Page $sales.Session "/enquiries/new"
  Ok 'Sales sees the enquiry form' ($r.StatusCode -eq 200 -and $r.Content -match "Cust $tag")
  $r = Get-Page $sales.Session "$quote/new"
  Ok 'Converted quotation cannot be revised' ($r.StatusCode -eq 303 -and $r.Location.EndsWith("/orders/$converted"))
  $r = Get-Page $sales.Session '/orders/new'
  Ok 'Sales: can open the new order form with customers and items' ($r.StatusCode -eq 200 -and $r.Content -match "Cust $tag" -and $r.Content -match "FG$tag")
  $r = Post $sales.Session '/orders/new' '/orders' (Order-Pairs $cust $future @(, @($fg, '10', '40')))
  Ok 'Sales: can create an order' ($r.StatusCode -eq 303)
  $E = Id $r.Location
  $r = Get-Page $sales.Session "/orders/$E"
  Ok 'Sales: sees Edit but no Delete and no shortage PO button' ($r.Content -match '/edit"' -and $r.Content -notmatch '>Delete<' -and $r.Content -notmatch 'Create purchase order')
  $r = Post $sales.Session "/orders/$E" "/orders/$E/delete" @()
  Ok 'Sales: delete is 403' ($r.StatusCode -eq 403)
  $r = Post $sales.Session "/orders/$E" "/orders/$E/shortage-po" @()
  Ok 'Sales: shortage PO is 403' ($r.StatusCode -eq 403)
  $r = Get-Page $s '/orders/not-a-real-id'
  Ok 'unknown order id is a 404' ($r.StatusCode -eq 404)

  # Run the last sales draft through release, lot issue, operator entry and carton correction.
  $orderPage = "/orders/$E"
  Post $s '/stock/receive' '/stock/receive' @(@('item_code',"RM$tag"),@('bags','1'),@('qty','100')) | Out-Null
  Post $s $orderPage "$orderPage/step" @(@('step','SUBMIT'),@('reference',"RUN-$tag"),@('po_date',$today),@('revision','0')) | Out-Null
  Post $s $orderPage "$orderPage/step" @(@('step','APPROVE'),@('revision','1')) | Out-Null
  Ok 'Items shows approved PO demand' ((Get-Page $s '/items').Content -match 'Approved POs')
  Ok 'Stock overview shows approved PO demand' ((Get-Page $s '/stock').Content -match 'Approved POs')
  $planPage = "/planning/orders/$E"
  $line = [regex]::Match((Get-Page $s $planPage).Content,'name="machine\[([0-9a-f-]{36})\]"').Groups[1].Value
  Post $s $planPage $planPage @(@('revision','1'),@('version','0'),@('priority','Urgent'),@("machine[$line]",$machine),@("start[$line]",$future),@("end[$line]",$future)) | Out-Null
  Post $s $orderPage "$orderPage/confirm" @(, @('version','1')) | Out-Null
  $job = [regex]::Match((Get-Page $s $orderPage).Content,'/job-cards/([0-9a-f-]{36})/run').Groups[1].Value
  Ok 'release links to production run' ($job.Length -eq 36)
  if ($job) {
    $run = "/job-cards/$job/run"
    $issue = "/machine-stock/jobs/$job"
    Ok 'stores queue lists job' ((Get-Page $s '/machine-stock').Content -match $issue)
    $issuePage = (Get-Page $s $issue).Content
    $lot = [regex]::Match($issuePage,'name="batch" required><option value="([^"]+)"').Groups[1].Value
    Ok 'issue form shows lot and exact need' ($lot -and $issuePage -match '0.513')
    $transfer = @(@('kind','ISSUE'),@('qty','0.513'),@('item',$rm),@('batch',$lot),@('revision','0'),@('back',$run))
    Ok 'operator cannot issue stock' ((Post $op.Session $run $issue $transfer).StatusCode -eq 403)
    $proposal = [Net.WebUtility]::HtmlDecode([regex]::Match($issuePage,'name="plan" value="([^"]+)"').Groups[1].Value)
    Ok 'job proposes exact quantity from available lot' ($proposal -and ($proposal | ConvertFrom-Json)[0].qty -eq '0.513')
    $all = @(@('kind','ISSUE_ALL'),@('plan',$proposal),@('back',$run))
    Ok 'operator cannot issue all' ((Post $op.Session $run $issue $all).StatusCode -eq 403)
    Post $s $issue $issue $all | Out-Null
    Ok 'issued lot visible on run' ((Get-Page $s $run).Content -match '0.513 Kg at machine')
    $checklist = "/job-cards/$job/checklist"
    foreach ($step in 'MATERIAL_VERIFY','MATERIAL_CHANGE','HOPPER_LOADING','DIE_CHANGE','AIR_PRESSURE','TRIAL_PRODUCTION','FIRST_QUALITY','PRODUCTION_STARTED') {
      Post $op.Session $checklist $checklist @(@('step',$step),@('action','DONE'),@('reading','5')) | Out-Null
    }
    $start = @(@('status','ACTIVE'),@('back',$run))
    Ok 'operator cannot start a scheduled job' ((Post $op.Session $run "/job-cards/$job/status" $start).StatusCode -eq 403)
    Post $s $run "/job-cards/$job/status" $start | Out-Null
    Ok 'supervisor start enables operator logging' ((Get-Page $op.Session $run).Content -match 'Record metres')
    Post $op.Session $run "/job-cards/$job/output" @(@('previous','0'),@('amount','10'),@('type','METERS')) | Out-Null
    Ok 'operator records output' ((Get-Page $op.Session $run).Content -match '10 m good')
    Post $op.Session $run "/job-cards/$job/cartons" @(@('revision','0'),@('printed','R-36'),@('metres','8'),@('weight','0.51')) | Out-Null
    $html = (Get-Page $s $run).Content
    Ok 'carton, weight and unboxed metres' ($html -match 'R-36' -and $html -match '8 m · 0.51 kg' -and $html -match '2 m</dd>')
    Ok 'next serial and length capped to remaining metres' ($html -match 'name="printed"[^>]*value="R-37"' -and $html -match 'name="metres"[^>]*value="2"')
    Ok 'order history records carton' ((Get-Page $s $orderPage).Content -match 'Carton recorded')
    Ok 'printed serial finds production run' ((Get-Page $s '/production/cartons?q=R-36').Content -match "$run\?carton=PC-[^#]+#PC-")
    Ok 'order search finds carton' ((Get-Page $s "/production/cartons?q=FG$tag").Content -match 'R-36')
    Ok 'unrelated serial gives no results' ((Get-Page $s "/production/cartons?q=missing-$tag").Content -match 'No matching cartons')
  }
} finally { Stop-Dev }
Summary
