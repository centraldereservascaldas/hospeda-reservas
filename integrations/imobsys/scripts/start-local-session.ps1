param([switch]$ServiceOnly)

$ErrorActionPreference = 'Stop'
$connectorRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$nodeCommand = Get-Command node -ErrorAction Stop
$nodePath = $nodeCommand.Source
$runtimeNodeModules = Join-Path $env:USERPROFILE '.cache\codex-runtimes\codex-primary-runtime\dependencies\node\node_modules'
$playwrightModule = Join-Path $runtimeNodeModules 'playwright'
$port = 8013
$baseUrl = "http://127.0.0.1:$port"

if (-not (Test-Path $playwrightModule)) {
    throw 'Playwright não está disponível no runtime local do Codex.'
}

function Get-ConnectorHealth {
    try {
        return Invoke-RestMethod -Uri "$baseUrl/api/health" -TimeoutSec 2
    } catch {
        return $null
    }
}

$health = Get-ConnectorHealth
if ($null -eq $health) {
    $listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
    if ($listener) {
        throw "A porta $port já está ocupada por outro serviço. Nenhuma alteração foi feita."
    }

    $previous = @{}
    foreach ($name in @('PORT', 'HOST', 'IMOBSYS_SANDBOX_FLOW_ENABLED', 'IMOBSYS_RESERVATION_CREATION_ENABLED', 'IMOBSYS_PLAYWRIGHT_MODULE')) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
    }
    try {
        $env:PORT = [string]$port
        $env:HOST = '127.0.0.1'
        $env:IMOBSYS_SANDBOX_FLOW_ENABLED = 'false'
        $env:IMOBSYS_RESERVATION_CREATION_ENABLED = 'false'
        $env:IMOBSYS_PLAYWRIGHT_MODULE = $playwrightModule
        $null = Start-Process -FilePath $nodePath -ArgumentList @('src/server.mjs') -WorkingDirectory $connectorRoot -WindowStyle Hidden -PassThru
    } finally {
        foreach ($name in $previous.Keys) {
            [Environment]::SetEnvironmentVariable($name, $previous[$name], 'Process')
        }
    }

    $deadline = (Get-Date).AddSeconds(30)
    do {
        Start-Sleep -Milliseconds 500
        $health = Get-ConnectorHealth
    } while ($null -eq $health -and (Get-Date) -lt $deadline)

    if ($null -eq $health -or $health.service -ne 'imobsys-connector-lab') {
        throw 'O conector ImobSys não ficou saudável; confira a porta e o processo Node.'
    }
}

if ($health.service -ne 'imobsys-connector-lab' -or $health.bookingEnabled -ne $false -or $health.paymentEnabled -ne $false) {
    throw 'O serviço ativo não corresponde ao conector isolado somente leitura.'
}

$status = Invoke-RestMethod -Uri "$baseUrl/api/admin/status" -TimeoutSec 5
Write-Host "Conector isolado saudável em $baseUrl" -ForegroundColor Green
Write-Host 'Reservas e pagamentos estão desligados.' -ForegroundColor Green

if ($ServiceOnly) {
    Write-Host 'Serviço pronto. Para abrir o executor autenticado, rode novamente sem -ServiceOnly.'
    exit 0
}

if ($status.browser.connected -eq $true) {
    Write-Host 'O executor já está conectado; não abri outra sessão.' -ForegroundColor Green
    exit 0
}

$previousPlaywrightModule = [Environment]::GetEnvironmentVariable('IMOBSYS_PLAYWRIGHT_MODULE', 'Process')
try {
    $env:IMOBSYS_PLAYWRIGHT_MODULE = $playwrightModule
    $worker = Start-Process -FilePath $nodePath -ArgumentList @('scripts/standalone-browser-worker.mjs') -WorkingDirectory $connectorRoot -PassThru
} finally {
    [Environment]::SetEnvironmentVariable('IMOBSYS_PLAYWRIGHT_MODULE', $previousPlaywrightModule, 'Process')
}
Write-Host 'Abri uma janela isolada da ImobSys. Entre uma vez na aba do operador; a outra aba é somente consulta.' -ForegroundColor Yellow
Write-Host 'Depois de entrar, confira browser.connected em http://127.0.0.1:8013/api/admin/status.'
Write-Host "Processo executor: $($worker.Id)"
