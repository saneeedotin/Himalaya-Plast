# Shared helpers for the HTTP smoke tests (dot-sourced by smoke_phase*.ps1).
# Needs PHP on PATH, PowerShell 7, a *_scratch database and config/dev-admin.txt
# (line 1 admin email, line 2 password). Tests write rows with random codes.
$ErrorActionPreference = 'Stop'
# Match HPOS factory dates even when the test runner is still on the previous UTC day.
function Get-FactoryTime {
  [TimeZoneInfo]::ConvertTimeBySystemTimeZoneId([DateTime]::UtcNow, 'Asia/Kolkata')
}

$root = Split-Path $PSScriptRoot -Parent
$php  = (Get-Command php -ErrorAction Stop).Source
$creds = if ($env:HPOS_TEST_LOGIN) { Get-Content -LiteralPath $env:HPOS_TEST_LOGIN } else { Get-Content "$root\config\dev-admin.txt" }
$testPort = if ($env:HPOS_TEST_PORT) { [int]$env:HPOS_TEST_PORT } else { 8099 }
if ($testPort -lt 1024 -or $testPort -gt 65535) { throw 'Invalid local test port.' }
$base = "http://127.0.0.1:$testPort"
$testDatabase = & $php -r 'require $argv[1]; echo App\Core\Config::get("db.name");' "$root\app\bootstrap.php"
if ($LASTEXITCODE -ne 0 -or "$testDatabase" -notmatch '(_scratch|_test)$') { throw 'HTTP tests require a disposable _scratch or _test database.' }
$global:pass = 0; $global:fail = 0
function Ok($label, [bool]$cond, $detail = '') { if ($cond) { $global:pass++; Write-Host "[PASS] $label" } else { $global:fail++; Write-Host "[FAIL] $label  ($detail)" } }

function New-Session { $h = New-Object System.Net.Http.HttpClientHandler; $h.AllowAutoRedirect = $false; $h.UseCookies = $true; $h.CookieContainer = New-Object System.Net.CookieContainer; New-Object System.Net.Http.HttpClient $h }
function Wrap($resp) { [pscustomobject]@{ StatusCode = [int]$resp.StatusCode; Content = $resp.Content.ReadAsStringAsync().GetAwaiter().GetResult(); Location = $(if ($resp.Headers.Location) { $resp.Headers.Location.ToString() } else { '' }) } }
function Send($s, $method, $path, $pairs = @()) {
  if ($method -eq 'POST') {
    if ($pairs.Count -gt 0 -and $pairs[0] -is [string]) { $pairs = @(, $pairs) }   # a lone @('name','value') arrives flattened
    $form = Wrap ($s.GetAsync("$base$($global:formPage)").GetAwaiter().GetResult())
    $token = [regex]::Match($form.Content, 'name="_csrf" value="([a-f0-9]+)"').Groups[1].Value
    $body = (@(, @('_csrf', $token)) + $pairs | ForEach-Object { [uri]::EscapeDataString($_[0]) + '=' + [uri]::EscapeDataString([string]$_[1]) }) -join '&'
    $content = New-Object System.Net.Http.StringContent($body, [Text.Encoding]::UTF8, 'application/x-www-form-urlencoded')
    $req = New-Object System.Net.Http.HttpRequestMessage([System.Net.Http.HttpMethod]::Post, "$base$path")
    $req.Content = $content
    $req.Headers.Referrer = [uri]"$base$($global:formPage)"
    $result = Wrap ($s.SendAsync($req).GetAwaiter().GetResult())
    # Match the app's clean address bar while retaining the actual redirect for the destination GET.
    if ($result.Location -match '[?&]_flash=[a-f0-9]{32}') {
      $s | Add-Member -Force -NotePropertyName RedirectUrl -NotePropertyValue $result.Location
      $result.Location = $result.Location -replace '[?&]_flash=[a-f0-9]{32}', ''
      $s | Add-Member -Force -NotePropertyName RedirectPath -NotePropertyValue ($result.Location -split '#')[0]
    }
    return $result
  }
  if ($s.RedirectUrl -and $s.RedirectPath -eq ($path -split '#')[0]) {
    $path = $s.RedirectUrl
    $s.RedirectUrl = $null
  }
  Wrap ($s.GetAsync("$base$path").GetAwaiter().GetResult())
}
function Get-Page($s, $path) { $global:formPage = $path; Send $s 'GET' $path }
function Post($s, $formPage, $path, $pairs) { $global:formPage = $formPage; Send $s 'POST' $path $pairs }
function Loc($r) { $r.Location }
function Id($loc) { (($loc -split '[?#]')[0] -split '/')[-1] }

function Submit-PlannedOrder($session, $order) {
  $page = "/orders/$order"
  Post $session $page "$page/step" @(@('step','SUBMIT'), @('reference',"PO-$order"), @('po_date',(Get-FactoryTime).ToString('yyyy-MM-dd')), @('revision','0')) | Out-Null
  Post $session $page "$page/step" @(@('step','APPROVE'), @('revision','1')) | Out-Null
  Post $session $page "$page/step" @(@('step','PLAN'), @('revision','1'), @('reference','Normal'), @('reason','Extruder one tomorrow')) | Out-Null
  Ok 'owner approval and planning' ((Get-Page $session $page).Content -match 'Production planned')
}


function Start-Dev {
  # A server left over from an earlier run would answer instead of ours, with the wrong config and account.
  if (Get-NetTCPConnection -LocalPort $testPort -State Listen -ErrorAction SilentlyContinue) { throw "Port $testPort is already in use. Choose a different HPOS_TEST_PORT." }
  $env:HPOS_PUSH_DRY_RUN = '1'   # a test run must never send a real push
  $global:srv = Start-Process $php -ArgumentList '-S', "127.0.0.1:$testPort", '-t', "`"$root\public`"", "`"$root\tools\dev-router.php`"" -PassThru -WindowStyle Hidden; Start-Sleep 2
  if ($srv.HasExited) { throw 'The isolated PHP test server failed to start.' }
}
function Stop-Dev { Stop-Process -Id $global:srv.Id -ErrorAction SilentlyContinue }
function Sign-In($email, $password) { $s = New-Session; $r = Post $s '/login' '/login' @(@('email', $email), @('password', $password)); [pscustomobject]@{ Session = $s; Response = $r } }
function Summary { Write-Host "`n$global:pass passed, $global:fail failed"; exit ([int]($global:fail -gt 0)) }

# Calls a stored procedure through tools/dbcall.php; returns the result sets as objects.
function Db-Call($proc, $argList) { $json = $argList | ConvertTo-Json -Compress -AsArray; $out = & $php "$root\tools\dbcall.php" $proc $json; if ($LASTEXITCODE -ne 0) { throw "dbcall $proc failed" }; $out | ConvertFrom-Json -NoEnumerate }   # -NoEnumerate: one result set with one row must stay a list of lists

function New-InvoiceFixture($customer, $order, $invoiceDate, $dueDate) {
  $json = ConvertTo-Json -InputObject @('@admin', $customer, $order, $null, $invoiceDate, $dueDate) -Compress
  $out = & $php "$root\tools\dbcall.php" sp_sales_invoice_create $json --out
  if ($LASTEXITCODE -ne 0) { throw 'Could not seed the historical invoice' }
  ($out | ConvertFrom-Json -NoEnumerate)[0]
}

function Set-InvoiceFixtureLines($invoice, $item, $quantity, $rate, $taxRate) {
  $lines = ConvertTo-Json -InputObject @(@{ itemId = $item; qty = $quantity; rate = $rate; taxRate = $taxRate }) -Compress
  Db-Call sp_sales_invoice_set_items @('@admin', $invoice, $lines) | Out-Null
}
