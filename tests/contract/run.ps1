# Ejecuta las pruebas de contrato contra una base de datos de PRUEBAS que se
# recrea vacía antes de cada prueba (nunca toca la base "facturas").
#
#   powershell -ExecutionPolicy Bypass -File tests\contract\run.ps1
#   powershell -ExecutionPolicy Bypass -File tests\contract\run.ps1 subscription api
#
# Levanta Laravel en http://127.0.0.1:8098 con el lector de comprobantes de
# pruebas (sin llamar a Claude). Ajusta las rutas de WAMP si cambian.

param([string[]]$Tests = @('api', 'multi_business', 'reports', 'inventory', 'statement', 'portal', 'subscription'))

$ErrorActionPreference = 'Stop'
$Php = 'C:\wamp64\bin\php\php8.3.28\php.exe'
$MariaDb = 'C:\wamp64\bin\mariadb\mariadb11.4.9\bin\mariadb.exe'
$Db = 'facturas_test_import'
$Port = 8098
$Root = Resolve-Path (Join-Path $PSScriptRoot '..\..')

function Reset-TestDb {
    & $MariaDb -h 127.0.0.1 -P 3307 -u root -e "DROP DATABASE IF EXISTS $Db; CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    $schema = (Get-Content (Join-Path $Root 'database\schema.sql') -Raw -Encoding UTF8) `
        -replace 'CREATE DATABASE IF NOT EXISTS facturas\b', "CREATE DATABASE IF NOT EXISTS $Db" `
        -replace 'USE facturas;', "USE $Db;"
    $tmp = New-TemporaryFile
    [IO.File]::WriteAllText($tmp, $schema, (New-Object Text.UTF8Encoding $false))
    & $MariaDb -h 127.0.0.1 -P 3307 -u root $Db -e "source $($tmp.FullName -replace '\\', '/')"
    Remove-Item $tmp
}

# Servidor de pruebas: misma app, otra base y lector de comprobantes falso.
$env:DB_DATABASE = $Db
$env:RECEIPT_READER = 'fake'
$server = $null
$failed = @()
try {
    foreach ($test in $Tests) {
        # Las pruebas anteriores a las suscripciones crean negocios sin pagar.
        $env:SUBSCRIPTIONS_ENFORCE = if ($test -eq 'subscription') { 'true' } else { 'false' }
        if ($server) { Stop-Process -Id $server.Id -Force; Start-Sleep -Milliseconds 300 }
        $server = Start-Process -FilePath $Php -WorkingDirectory (Join-Path $Root 'public') -PassThru -WindowStyle Hidden `
            -ArgumentList '-d', 'xdebug.mode=off', '-S', "127.0.0.1:$Port", '..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
        Start-Sleep -Milliseconds 800
        Reset-TestDb
        Write-Host "`n=== $test ===" -ForegroundColor Cyan
        & $Php -d xdebug.mode=off (Join-Path $Root "tests\contract\${test}_test.php") "http://127.0.0.1:$Port"
        if ($LASTEXITCODE -ne 0) { $failed += $test }
    }
} finally {
    if ($server) { Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue }
    Remove-Item Env:DB_DATABASE, Env:RECEIPT_READER, Env:SUBSCRIPTIONS_ENFORCE -ErrorAction SilentlyContinue
}
Write-Host ''
if ($failed) { Write-Host "Con fallos: $($failed -join ', ')" -ForegroundColor Red; exit 1 }
Write-Host 'Todas las pruebas pasaron.' -ForegroundColor Green
