# DATOS DEMOSTRATIVOS · entorno local de la presentación académica (nunca producción).
# Crea o actualiza una base SQLite propia de la demo (database/demo-sigo.sqlite, ignorada por git), aplica las
# migraciones, carga el seeder idempotente DemoInfraestructuraSeeder y levanta un servidor local.
# No lee ni modifica ningún .env: la configuración vive solo en las variables de este proceso. Los datos se conservan
# entre ejecuciones (no hay paso de borrado); repetir el script no los duplica.
#
# Uso:  powershell -ExecutionPolicy Bypass -File scripts\demo\preparar-demo.ps1 [-Puerto 8010] [-SoloPreparar] [-SoloServidor]
param([int]$Puerto = 8010, [switch]$SoloPreparar, [switch]$SoloServidor)
$ErrorActionPreference = 'Stop'

$raiz = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
Set-Location $raiz
$php = 'C:\php84\php.exe'
$base = Join-Path $raiz 'database\demo-sigo.sqlite'
$claveArchivo = Join-Path $raiz 'database\demo-sigo.key'   # *.key está ignorado
$contrasenaArchivo = Join-Path $raiz 'database\demo-sigo-clave.key'   # contraseña local de las cuentas demo (ignorada)

if (Test-Path (Join-Path $raiz 'bootstrap\cache\config.php')) {
    throw 'Hay una configuración en caché (bootstrap/cache/config.php); la demo necesita la configuración de este proceso.'
}
if (-not (Test-Path $claveArchivo)) {
    $bytes = New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    [IO.File]::WriteAllText($claveArchivo, 'base64:' + [Convert]::ToBase64String($bytes))
}

$env:APP_NAME = 'SIGO'
$env:APP_ENV = 'local'
$env:APP_DEBUG = 'false'
$env:APP_KEY = [IO.File]::ReadAllText($claveArchivo).Trim()
if (Test-Path $contrasenaArchivo) { $env:SIGO_DEMO_CONTRASENA = [IO.File]::ReadAllText($contrasenaArchivo).Trim() }
$env:APP_URL = "http://127.0.0.1:$Puerto"
$env:APP_LOCALE = 'es'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = $base
$env:SESSION_DRIVER = 'database'
$env:CACHE_STORE = 'database'
$env:QUEUE_CONNECTION = 'sync'
$env:MAIL_MAILER = 'log'

if (-not $SoloServidor) {
    if (-not (Test-Path $base)) { New-Item -ItemType File -Path $base | Out-Null }
    & $php artisan migrate --force
    if ($LASTEXITCODE -ne 0) { throw 'Las migraciones fallaron.' }
    & $php artisan db:seed --class='Database\Seeders\DemoInfraestructuraSeeder' --force
    if ($LASTEXITCODE -ne 0) { throw 'El seeder demostrativo falló.' }
    Write-Host 'Datos demostrativos listos. Cuentas *@demo.sigo; la clave local esta en database/demo-sigo-clave.key (o en storage/app/private/demo-credenciales.txt si se genero).'
}
if (-not $SoloPreparar) {
    Write-Host "Servidor de la demo en http://127.0.0.1:$Puerto (Ctrl+C para detener)."
    # El router de Laravel usa el directorio actual como raíz pública.
    Set-Location (Join-Path $raiz 'public')
    & $php -S "127.0.0.1:$Puerto" (Join-Path $raiz 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php')
}
