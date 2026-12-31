# test-combined-v1.ps1 - Combined regression, all work to main 0a40a05
# Disposable DB only. Run from repo root. Expected: COMBINED TEST PASS
$ErrorActionPreference = 'Continue'
Write-Host 'test-combined-v1.ps1'
$base = 'http://127.0.0.1:8100'
$script:pass = 0
$script:fail = 0
function Check($name, $condition, $detail) {
    if ($condition) { Write-Host "PASS  $name" -ForegroundColor Green; $script:pass++ }
    else { Write-Host "FAIL  $name  $detail" -ForegroundColor Red; $script:fail++ }
}
function Approx($a, $b) { return [math]::Abs([double]$a - [double]$b) -lt 0.01 }
function Call-Api($method, $path, $body, $token, $extraHeaders) {
    $headers = @{}
    if ($token) { $headers['Authorization'] = "Bearer $token" }
    if ($extraHeaders) { foreach ($k in $extraHeaders.Keys) { $headers[$k] = $extraHeaders[$k] } }
    $params = @{ Method = $method; Uri = "$base$path"; Headers = $headers; UseBasicParsing = $true; TimeoutSec = 20 }
    if ($null -ne $body) {
        $params['Body'] = ($body | ConvertTo-Json -Compress -Depth 8)
        $params['ContentType'] = 'application/json'
    }
    try {
        $r = Invoke-WebRequest @params
        return @{ Status = [int]$r.StatusCode; Json = ($r.Content | ConvertFrom-Json) }
    } catch {
        $resp = $_.Exception.Response
        if ($resp) {
            $reader = New-Object System.IO.StreamReader($resp.GetResponseStream())
            $text = $reader.ReadToEnd(); $json = $null
            try { $json = $text | ConvertFrom-Json } catch {}
            return @{ Status = [int]$resp.StatusCode; Json = $json }
        }
        throw
    }
}
function Invoke-TestSql($sql) {
    $out = $sql | docker exec -i pr2b-test-mysql sh -c 'mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" pr2b_combined_fresh'
    return ($out | Out-String).Trim()
}
docker start pr2b-test-mysql | Out-Null
$ready = $false
foreach ($i in 1..15) {
    docker exec pr2b-test-mysql sh -c 'mysqladmin -uroot -p"$MYSQL_ROOT_PASSWORD" ping' 2>$null | Out-Null
    if ($LASTEXITCODE -eq 0) { $ready = $true; break }
    Start-Sleep -Seconds 2
}
if (-not $ready) { Write-Host 'SETUP FAILURE: MySQL container not ready - Docker Desktop chal raha hai?'; exit 1 }
'DROP DATABASE IF EXISTS pr2b_combined_fresh; CREATE DATABASE pr2b_combined_fresh;' |
    docker exec -i pr2b-test-mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'
if ($LASTEXITCODE -ne 0) { Write-Host 'SETUP FAILURE: database reset'; exit 1 }
docker cp '.\php-backend\database.sql' pr2b-test-mysql:/tmp/database-combined.sql | Out-Null
docker exec pr2b-test-mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" pr2b_combined_fresh < /tmp/database-combined.sql'
if ($LASTEXITCODE -ne 0) { Write-Host 'SETUP FAILURE: schema import'; exit 1 }
docker cp '.\php-backend\seed.sql' pr2b-test-mysql:/tmp/seed-combined.sql | Out-Null
docker exec pr2b-test-mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" pr2b_combined_fresh < /tmp/seed-combined.sql'
if ($LASTEXITCODE -ne 0) { Write-Host 'SETUP FAILURE: seed import'; exit 1 }
$migCount = (Get-ChildItem '.\php-backend\migrations' -Filter '*.sql').Count
$mig = Invoke-TestSql "SELECT CONCAT((SELECT COUNT(*) FROM schema_migrations), '-', (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='pr2b_combined_fresh' AND TABLE_NAME IN ('paint_card_returns','hawala_orders','rate_limit_buckets','loading_fee_payments','hawala_requests','general_loans')));"
Check "Fresh DB migrations 001-$migCount objects" ($mig -eq "$migCount-6") "objects=$mig expected=$migCount-6"
$env:APP_ENV = 'local'; $env:DB_HOST = '127.0.0.1'; $env:DB_PORT = '3307'
$env:DB_NAME = 'pr2b_combined_fresh'; $env:DB_USER = 'root'
$env:SETUP_TOKEN = 'combined-setup-token-0123456789ab'
if (-not $env:DB_PASS) {
    $s = Read-Host 'MySQL test password likhein' -AsSecureString
    $env:DB_PASS = [System.Net.NetworkCredential]::new('', $s).Password
}
$logFile = Join-Path $env:TEMP 'combined-php-server.log'
$server = Start-Process -FilePath 'C:\xampp\php\php.exe' `
    -ArgumentList '-S', '127.0.0.1:8100', '-t', '.\php-backend', '.\php-backend\index.php' `
    -PassThru -WindowStyle Hidden -RedirectStandardError $logFile
try {
    $up = $false
    foreach ($i in 1..15) {
        try { $st = Call-Api 'GET' '/api/auth/setup-status' $null $null $null
              if ($st.Status -eq 200) { $up = $true; break } } catch {}
        Start-Sleep -Seconds 1
    }
    if (-not $up) { throw 'Server start nahi hua' }
    $badSetup = Call-Api 'POST' '/api/auth/setup' @{ name='Test Admin'; username='testadmin'; email='admin@test.local'; password='TestAdmin123' } $null $null
    Check 'Setup without token blocked' ($badSetup.Status -in 403,503) "status=$($badSetup.Status)"
    $okSetup = Call-Api 'POST' '/api/auth/setup' @{ name='Test Admin'; username='testadmin'; email='admin@test.local'; password='TestAdmin123'; setup_token='combined-setup-token-0123456789ab' } $null $null
    $login = Call-Api 'POST' '/api/auth/login' @{ username='testadmin'; password='TestAdmin123' } $null $null
    $token = $login.Json.data.token
    Check 'Setup with token + admin login' (($okSetup.Status -in 200,201) -and ($login.Status -eq 200) -and $token) "setup=$($okSetup.Status) login=$($login.Status)"
    if ($login.Status -ne 200) { throw 'Admin login fail' }
    $cashier = Call-Api 'POST' '/api/users' @{ name='Combined Cashier'; username='combcashier'; email='combcashier@test.local'; password='Cashier12345'; role_id=2; branch_id=1 } $token $null
    $clogin = Call-Api 'POST' '/api/auth/login' @{ username='combcashier'; password='Cashier12345' } $null $null
    $ctoken = $clogin.Json.data.token
    Check 'Cashier created + login' (($cashier.Status -in 200,201) -and ($clogin.Status -eq 200) -and $ctoken) "cashier=$($cashier.Status) login=$($clogin.Status)"
    $branch = Call-Api 'POST' '/api/branches' @{ name='Combined Branch 2'; code='CB2'; address='Test Road'; phone='03000000002' } $token $null
    Check 'Branch created' ($branch.Status -in 200,201) "status=$($branch.Status) msg=$($branch.Json.message)"
    $aOpen = Call-Api 'POST' '/api/cash-drawer/open' @{ opening_balance=100000 } $token $null
    $cOpen = Call-Api 'POST' '/api/cash-drawer/open' @{ opening_balance=5000 } $ctoken $null
    Check 'Admin + cashier drawers open' (($aOpen.Status -in 200,201) -and ($cOpen.Status -in 200,201)) "a=$($aOpen.Status) c=$($cOpen.Status)"

    $supplier = Call-Api 'POST' '/api/suppliers' @{ name='Combined Supplier'; phone='03000000019' } $token $null
    $supplierId = [int]$supplier.Json.data.id
    $prod = Call-Api 'POST' '/api/products' @{ name='Combined Cement'; sku='COMB-1'; brand='CombBrand'; category_id=1; unit='Bag'; purchase_price=500; selling_price=1000; wholesale_price=900 } $token @{ 'Idempotency-Key'='comb-prod-1' }
    $prodId = [int]$prod.Json.data.id
    Check 'Product created' (($prod.Status -in 200,201) -and ($prodId -gt 0)) "status=$($prod.Status) msg=$($prod.Json.message)"
    $buy = Call-Api 'POST' '/api/purchases' @{ supplier_id=$supplierId; paid_amount=6000; payment_method='Cash'; items=@(@{ product_id=$prodId; quantity=20; unit_cost=500 }) } $token @{ 'Idempotency-Key'='comb-buy-1' }
    Check 'Purchase stock, partial paid' (($buy.Status -in 200,201)) "buy=$($buy.Status) msg=$($buy.Json.message)"
    $supPay = Call-Api 'POST' "/api/suppliers/$supplierId/payments" @{ amount=4000; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-suppay-1' }
    Check 'Supplier payment clears payable' ($supPay.Status -in 200,201) "status=$($supPay.Status) msg=$($supPay.Json.message)"

    # Storefront visibility + no price leak
    $pub1 = Call-Api 'GET' '/api/products?search=Combined' $null $null $null
    $pubProd = @($pub1.Json.data | Where-Object { $_.id -eq $prodId })[0]
    Check 'Public storefront shows product, no price leak' (($null -ne $pubProd) -and ($null -eq $pubProd.selling_price) -and ($null -eq $pubProd.purchase_price)) "found=$($null -ne $pubProd) sell=$($pubProd.selling_price)"
    $off = Call-Api 'PUT' "/api/products/$prodId" @{ show_on_storefront=$false } $token $null
    $pub2 = Call-Api 'GET' '/api/products?search=Combined' $null $null $null
    Check 'Storefront toggle off hides public' (($off.Status -in 200,201) -and (@($pub2.Json.data | ForEach-Object { $_.id }) -notcontains $prodId)) "off=$($off.Status)"
    $on = Call-Api 'PUT' "/api/products/$prodId" @{ show_on_storefront=$true } $token $null
    $pub3 = Call-Api 'GET' '/api/products?search=Combined' $null $null $null
    Check 'Storefront toggle on shows public' (($on.Status -in 200,201) -and (@($pub3.Json.data | ForEach-Object { $_.id }) -contains $prodId)) "on=$($on.Status)"

    # POS sale khata + partial + customer payment + ledger
    $sale = Call-Api 'POST' '/api/sales' @{ customer_phone='03077770001'; customer_name='Khata Customer'; items=@(@{ product_id=$prodId; quantity=4 }); paid_amount=1500; tendered_amount=1500; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-sale-1' }
    $saleId = [int]$sale.Json.data.sale_id
    $custId = [int]$sale.Json.data.customer_id
    Check 'POS khata sale total 4000 due 2500' (($sale.Status -in 200,201) -and (Approx $sale.Json.data.grand_total 4000) -and (Approx $sale.Json.data.due_amount 2500)) "status=$($sale.Status) total=$($sale.Json.data.grand_total) due=$($sale.Json.data.due_amount) msg=$($sale.Json.message)"
    $saleReplay = Call-Api 'POST' '/api/sales' @{ customer_phone='03077770001'; customer_name='Khata Customer'; items=@(@{ product_id=$prodId; quantity=4 }); paid_amount=1500; tendered_amount=1500; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-sale-1' }
    Check 'Sale idempotent replay same id' ([int]$saleReplay.Json.data.sale_id -eq $saleId) "a=$saleId b=$($saleReplay.Json.data.sale_id)"
    $custPay = Call-Api 'POST' "/api/customers/$custId/payments" @{ amount=1000; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-custpay-1' }
    Check 'Customer partial payment ok' ($custPay.Status -in 200,201) "status=$($custPay.Status) msg=$($custPay.Json.message)"
    $ledger = Call-Api 'GET' "/api/customers/$custId/ledger" $null $token $null
    Check 'Customer ledger loads' (($ledger.Status -eq 200) -and ($null -ne $ledger.Json.data)) "status=$($ledger.Status)"
    $ret = Call-Api 'POST' "/api/sales/$saleId/returns" @{ items=@(@{ product_id=$prodId; quantity=1 }); reason='combined return'; refund_type='AUTO' } $token @{ 'Idempotency-Key'='comb-return-1' }
    Check 'Sales return, due offset cash refund 0' (($ret.Status -in 200,201) -and (Approx $ret.Json.data.cash_refund_amount 0)) "status=$($ret.Status) cash=$($ret.Json.data.cash_refund_amount) msg=$($ret.Json.message)"

    # Estimate / quotation convert + reconvert blocked
    $quote = Call-Api 'POST' '/api/quotations' @{ customer_name='Estimate Customer'; customer_phone='03077770002'; items=@(@{ product_id=$prodId; quantity=2; unit_price=1000 }); discount_amount=0; loading_fee=0 } $token @{ 'Idempotency-Key'='comb-quote-1' }
    $quoteId = [int]$quote.Json.data.id
    Check 'Estimate created total 2000' (($quote.Status -in 200,201) -and (Approx $quote.Json.data.grand_total 2000)) "status=$($quote.Status) total=$($quote.Json.data.grand_total) msg=$($quote.Json.message)"
    $conv = Call-Api 'POST' "/api/quotations/$quoteId/convert-to-sale" @{ paid_amount=2000; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-conv-1' }
    Check 'Quotation convert to sale ok' ($conv.Status -in 200,201) "status=$($conv.Status) msg=$($conv.Json.message)"
    $conv2 = Call-Api 'POST' "/api/quotations/$quoteId/convert-to-sale" @{ paid_amount=2000; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-conv-2' }
    Check 'Quotation reconvert blocked' ($conv2.Status -ge 400) "status=$($conv2.Status)"

    # Void delivered goods guard
    $voidSale = Call-Api 'POST' '/api/sales' @{ customer_phone='03077770003'; customer_name='Void Customer'; items=@(@{ product_id=$prodId; quantity=1 }); paid_amount=1000; tendered_amount=1000; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-sale-void' }
    $voidSaleId = [int]$voidSale.Json.data.sale_id
    $voidBad = Call-Api 'POST' "/api/sales/$voidSaleId/void" @{ reason='combined void' } $token $null
    Check 'Void delivered without goods 422' ($voidBad.Status -eq 422) "status=$($voidBad.Status) msg=$($voidBad.Json.message)"
    $voidOk = Call-Api 'POST' "/api/sales/$voidSaleId/void" @{ reason='combined void'; goods_received=$true } $token $null
    Check 'Void delivered with goods ok' ($voidOk.Status -in 200,201) "status=$($voidOk.Status) msg=$($voidOk.Json.message)"

    # Cashier caps
    $bigDisc = Call-Api 'POST' '/api/sales' @{ customer_phone='03077770004'; customer_name='Cap Customer'; items=@(@{ product_id=$prodId; quantity=2 }); discount_amount=200; paid_amount=1800; tendered_amount=1800; payment_method='Cash' } $ctoken @{ 'Idempotency-Key'='comb-cap-disc' }
    Check 'Cashier discount over 5% blocked' ($bigDisc.Status -eq 403) "status=$($bigDisc.Status) msg=$($bigDisc.Json.message)"
    $bigExp = Call-Api 'POST' '/api/expenses' @{ title='Big expense'; category='General'; amount=6000; payment_method='Cash' } $ctoken @{ 'Idempotency-Key'='comb-cap-exp' }
    Check 'Cashier cash expense over 5000 blocked' ($bigExp.Status -eq 403) "status=$($bigExp.Status) msg=$($bigExp.Json.message)"
    $expOk = Call-Api 'POST' '/api/expenses' @{ title='Shop expense'; category='General'; amount=500; payment_method='Cash' } $token @{ 'Idempotency-Key'='comb-exp-1' }
    Check 'Admin expense ok' ($expOk.Status -in 200,201) "status=$($expOk.Status) msg=$($expOk.Json.message)"

    # Paint cards
    $paintBad = Call-Api 'POST' '/api/paint-cards' @{ supplier_id=$supplierId; card_amount=250; paid_to_name='Painter'; paid_to_mobile='03088880001' } $token @{ 'Idempotency-Key'='comb-paint-bad' }
    Check 'Paint amount 250 rejected 422' ($paintBad.Status -eq 422) "status=$($paintBad.Status)"
    $paint150 = Call-Api 'POST' '/api/paint-cards' @{ supplier_id=$supplierId; card_amount=150; paid_to_name='Painter'; paid_to_mobile='03088880001' } $token @{ 'Idempotency-Key'='comb-paint-150' }
    $paint500 = Call-Api 'POST' '/api/paint-cards' @{ supplier_id=$supplierId; card_amount=500; paid_to_name='Painter'; paid_to_mobile='03088880001' } $token @{ 'Idempotency-Key'='comb-paint-500' }
    Check 'Paint 150 + 500 accepted' (($paint150.Status -in 200,201) -and ($paint500.Status -in 200,201)) "150=$($paint150.Status) 500=$($paint500.Status)"
    $settle = Call-Api 'POST' '/api/paint-cards/settlements' @{ supplier_id=$supplierId; amount=200; method='Cash' } $token @{ 'Idempotency-Key'='comb-settle-1' }
    Check 'Paint settlement cash ok' ($settle.Status -in 200,201) "status=$($settle.Status) msg=$($settle.Json.message)"

    # Hawala direct optional CNIC + funds + order mandatory CNIC
    $hawDirect = Call-Api 'POST' '/api/hawala/payments' @{ sender_name='Saudi Sender'; receiver_name='Direct Receiver'; receiver_mobile='03088880002'; amount=1000 } $token @{ 'Idempotency-Key'='comb-haw-direct' }
    Check 'Hawala direct without CNIC ok' ($hawDirect.Status -in 200,201) "status=$($hawDirect.Status) msg=$($hawDirect.Json.message)"
    $fundCash = Call-Api 'POST' '/api/hawala/funds' @{ type='ADVANCE'; amount=2000; method='Cash' } $token @{ 'Idempotency-Key'='comb-fund-cash' }
    $fundBank = Call-Api 'POST' '/api/hawala/funds' @{ type='SETTLEMENT'; amount=3000; method='Bank' } $token @{ 'Idempotency-Key'='comb-fund-bank' }
    Check 'Hawala client funds cash + bank' (($fundCash.Status -in 200,201) -and ($fundBank.Status -in 200,201)) "cash=$($fundCash.Status) bank=$($fundBank.Status)"
    $order = Call-Api 'POST' '/api/hawala/orders' @{ sender_name='Order Sender'; receivers=@(@{ name='Order Receiver'; mobile='03088880003'; amount=1000 }) } $token @{ 'Idempotency-Key'='comb-order-1' }
    $orderId = [int]$order.Json.data.id
    $recvId = [int]$order.Json.data.receivers[0].id
    if ($recvId -le 0) { $recvId = [int]$order.Json.orders[0].receivers[0].id }
    Check 'Hawala order created' (($order.Status -in 200,201) -and ($recvId -gt 0)) "status=$($order.Status) recv=$recvId msg=$($order.Json.message)"
    $payNoCnic = Call-Api 'POST' "/api/hawala/receivers/$recvId/pay" @{} $token @{ 'Idempotency-Key'='comb-pay-nocnic' }
    Check 'Order receiver pay without CNIC 422' ($payNoCnic.Status -eq 422) "status=$($payNoCnic.Status) msg=$($payNoCnic.Json.message)"
    $payOk = Call-Api 'POST' "/api/hawala/receivers/$recvId/pay" @{ cnic='35202-1234567-1' } $token @{ 'Idempotency-Key'='comb-pay-ok' }
    Check 'Order receiver pay with CNIC ok' ($payOk.Status -in 200,201) "status=$($payOk.Status) msg=$($payOk.Json.message)"
    $hawAdmin = Call-Api 'GET' '/api/hawala' $null $token $null
    $adminOrder = @($hawAdmin.Json.orders | Where-Object { $_.id -eq $orderId })[0]
    $adminRecv = @($adminOrder.receivers | Where-Object { $_.id -eq $recvId })[0]
    Check 'Receipt fields: paid receiver + CNIC + amount' (($adminRecv.status -eq 'PAID') -and ($adminRecv.receiver_cnic -eq '35202-1234567-1') -and (Approx $adminRecv.amount 1000)) "status=$($adminRecv.status) cnic=$($adminRecv.receiver_cnic)"
    $hawCashier = Call-Api 'GET' '/api/hawala' $null $ctoken $null
    $cashOrder = @($hawCashier.Json.orders | Where-Object { $_.id -eq $orderId })[0]
    $cashRecv = @($cashOrder.receivers | Where-Object { $_.id -eq $recvId })[0]
    Check 'Cashier CNIC masked' (($cashRecv.receiver_cnic.Contains('*******')) -and ($cashRecv.receiver_cnic -ne '35202-1234567-1')) "cnic=$($cashRecv.receiver_cnic)"

    # Reports / zakat / dashboard basis
    $today = Get-Date -Format 'yyyy-MM-dd'
    $daily = Call-Api 'GET' "/api/reports/daily?date=$today" $null $token $null
    $rows = @($daily.Json.data.branches); if ($rows.Count -eq 0) { $rows = @($daily.Json.data) }
    $row = @($rows | Where-Object { $_.branch_id -eq 1 })[0]; if (-not $row) { $row = $rows[0] }
    Check 'Daily report paint + hawala cash' (($daily.Status -eq 200) -and (Approx $row.paint_card_cash_out 650) -and (Approx $row.hawala_cash_out 2000) -and (Approx $row.hawala_client_cash_received 2000) -and (Approx $row.hawala_client_bank_received 3000)) "paint=$($row.paint_card_cash_out) hawOut=$($row.hawala_cash_out) hawCash=$($row.hawala_client_cash_received) hawBank=$($row.hawala_client_bank_received)"
    $pl = Call-Api 'GET' '/api/reports/profit-loss' $null $token $null
    Check 'Profit and loss loads' ($pl.Status -eq 200) "status=$($pl.Status) msg=$($pl.Json.message)"
    $dash = Call-Api 'GET' '/api/dashboard/metrics' $null $token $null
    Check 'Dashboard basis labelled' (($dash.Status -eq 200) -and ($dash.Json.data.basis_note -match 'sale-date')) "status=$($dash.Status)"
    $zakat = Call-Api 'GET' '/api/zakat/calculate' $null $token $null
    Check 'Zakat paint + hawala fields' (($zakat.Status -eq 200) -and ($null -ne $zakat.Json.data.paint_card_claim_receivable) -and ($null -ne $zakat.Json.data.hawala_receivable)) "status=$($zakat.Status)"

    # Bulk price idempotency
    $bulkBody = @{ action_type='PERCENTAGE_INCREASE'; adjustment_value=10; round_to=0; reason='combined test'; product_ids=@($prodId) }
    $bulk1 = Call-Api 'POST' '/api/products/bulk-price-update' $bulkBody $token @{ 'Idempotency-Key'='comb-bulk-1' }
    $bulk2 = Call-Api 'POST' '/api/products/bulk-price-update' $bulkBody $token @{ 'Idempotency-Key'='comb-bulk-1' }
    $pNow = @((Call-Api 'GET' '/api/products?search=Combined' $null $token $null).Json.data | Where-Object { $_.id -eq $prodId })[0]
    Check 'Bulk price retry no double apply' (($bulk1.Status -in 200,201) -and ($bulk2.Json.data.idempotent_replay -eq $true) -and (Approx $pNow.selling_price 1100)) "b1=$($bulk1.Status) replay=$($bulk2.Json.data.idempotent_replay) price=$($pNow.selling_price)"

    # Drawer expected + close
    $status = Call-Api 'GET' '/api/cash-drawer/status' $null $token $null
    $shiftId = [int]$status.Json.data.shift.id
    $expected = [double]$status.Json.data.shift.expected_closing_cash
    Check 'Drawer expected cash present' (($status.Status -eq 200) -and ($shiftId -gt 0) -and ($expected -gt 0)) "shift=$shiftId expected=$expected"
    $close = Call-Api 'POST' '/api/cash-drawer/close' @{ shift_id=$shiftId; actual_closing_cash=$expected } $token $null
    Check 'Drawer close at expected ok' ($close.Status -in 200,201) "status=$($close.Status) msg=$($close.Json.message)"
} catch {
    Write-Host "SETUP FAILURE: $($_.Exception.Message)" -ForegroundColor Red
    if (Test-Path $logFile) { Get-Content $logFile -Tail 20 }
    $script:fail++
} finally {
    if ($server) { Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue }
}
Write-Host ""
Write-Host "Passed: $script:pass  Failed: $script:fail"
if ($script:fail -eq 0) { Write-Host 'COMBINED TEST PASS' -ForegroundColor Green; exit 0 }
Write-Host 'COMBINED TEST FAIL' -ForegroundColor Red; exit 1
