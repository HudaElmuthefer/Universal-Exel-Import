# Detect/install XAMPP (PHP+MySQL), Composer, Node.js and Python; set up and launch
# the whole stack (Laravel API + Python intelligence worker + React/Vite UI).
$ErrorActionPreference = "Stop"

# ضبط ترميز النص البرمجي لمنع الرموز الغريبة عند التعامل مع المخرجات
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$OutputEncoding = [System.Text.Encoding]::UTF8

$RootDir = Split-Path -Parent $PSScriptRoot
$BackendDir = Join-Path $RootDir "backend"
$FrontendDir = Join-Path $RootDir "frontend"
$BackendPort = 8000
$FrontendPort = 5173
$PythonPort = 8765
$MySqlPort = 3306
$AgentDbName = "universal_ai_importer"

function Write-Step($msg) {
    Write-Host "==> $msg" -ForegroundColor Cyan
}

function Stop-PortProcess([int]$Port) {
    try {
        $connections = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
        foreach ($connection in $connections) {
            if ($connection.OwningProcess -and $connection.OwningProcess -ne $PID) {
                Stop-Process -Id $connection.OwningProcess -Force -ErrorAction SilentlyContinue
            }
        }
    } catch {
        $lines = netstat -ano -p tcp | Select-String ":$Port\s+.*LISTENING\s+(\d+)$"
        foreach ($line in $lines) {
            if ($line.Matches.Count -gt 0) {
                $processId = [int]$line.Matches[0].Groups[1].Value
                if ($processId -and $processId -ne $PID) {
                    Stop-Process -Id $processId -Force -ErrorAction SilentlyContinue
                }
            }
        }
    }
}

function Find-XamppRoot {
    foreach ($candidate in @("C:\xampp", "C:\Program Files\XAMPP")) {
        if (Test-Path (Join-Path $candidate "php\php.exe")) {
            return $candidate
        }
    }
    return $null
}

# --- 1. XAMPP (PHP + MySQL) -------------------------------------------------
Write-Step "Checking for PHP + MySQL (XAMPP)..."
$xamppRoot = Find-XamppRoot
if (-not $xamppRoot) {
    Write-Step "XAMPP not found. Installing via winget (ApacheFriends.Xampp.8.2)..."
    winget install --id ApacheFriends.Xampp.8.2 --silent --accept-package-agreements --accept-source-agreements | Out-Null
    Start-Sleep -Seconds 5
    $xamppRoot = Find-XamppRoot
    if (-not $xamppRoot) {
        Write-Host "XAMPP install did not complete automatically. Please install it manually from https://www.apachefriends.org and re-run run.bat." -ForegroundColor Red
        exit 1
    }
}
$phpExe = Join-Path $xamppRoot "php\php.exe"
$mysqldExe = Join-Path $xamppRoot "mysql\bin\mysqld.exe"
$mysqlExe = Join-Path $xamppRoot "mysql\bin\mysql.exe"
$myIni = Join-Path $xamppRoot "mysql\bin\my.ini"
Write-Host "Using PHP: $phpExe"

# --- 2. MySQL server running? -----------------------------------------------
Write-Step "Checking MySQL server on port $MySqlPort..."
$mysqlUp = (Test-NetConnection -ComputerName 127.0.0.1 -Port $MySqlPort -WarningAction SilentlyContinue -InformationLevel Quiet)
if (-not $mysqlUp) {
    Write-Step "Starting MySQL server..."
    Start-Process -FilePath $mysqldExe -ArgumentList @("--defaults-file=$myIni", "--standalone") -WindowStyle Hidden
    $waited = 0
    while (-not $mysqlUp -and $waited -lt 30) {
        Start-Sleep -Seconds 2
        $waited += 2
        $mysqlUp = (Test-NetConnection -ComputerName 127.0.0.1 -Port $MySqlPort -WarningAction SilentlyContinue -InformationLevel Quiet)
    }
    if (-not $mysqlUp) {
        Write-Host "MySQL did not come up after 30s. Check $xamppRoot\mysql\data\*.err for details." -ForegroundColor Red
        exit 1
    }
}
Write-Host "MySQL is up."

# --- 3. Agent database exists? ----------------------------------------------
Write-Step "Ensuring database '$AgentDbName' exists..."
& $mysqlExe -u root -e "CREATE DATABASE IF NOT EXISTS $AgentDbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# --- 4. Composer -------------------------------------------------------------
Write-Step "Checking for Composer..."
$composerCmd = Get-Command composer -ErrorAction SilentlyContinue
$composerPhar = Join-Path $PSScriptRoot "vendor\composer.phar"
if (-not $composerCmd -and -not (Test-Path $composerPhar)) {
    Write-Step "Composer not found. Downloading official installer..."
    New-Item -ItemType Directory -Force -Path (Join-Path $PSScriptRoot "vendor") | Out-Null
    $ProgressPreference = 'SilentlyContinue' # إخفاء شريط التقدم لمنع تشوه الرموز
    Invoke-WebRequest -Uri "https://getcomposer.org/installer" -OutFile (Join-Path $PSScriptRoot "vendor\composer-setup.php")
    $ProgressPreference = 'Continue'
    & $phpExe (Join-Path $PSScriptRoot "vendor\composer-setup.php") "--install-dir=$(Join-Path $PSScriptRoot 'vendor')" "--filename=composer.phar"
    Remove-Item (Join-Path $PSScriptRoot "vendor\composer-setup.php")
}
function Invoke-Composer {
    param([string[]]$ComposerArgs)
    if ($composerCmd) {
        & composer @ComposerArgs
    } else {
        & $phpExe $composerPhar @ComposerArgs
    }
}

# --- 5. Node.js --------------------------------------------------------------
Write-Step "Checking for Node.js/npm..."
$npmCmd = Get-Command npm -ErrorAction SilentlyContinue
if (-not $npmCmd) {
    Write-Step "Node.js not found. Installing via winget (OpenJS.NodeJS.LTS)..."
    winget install --id OpenJS.NodeJS.LTS --silent --accept-package-agreements --accept-source-agreements | Out-Null
    $env:Path = [System.Environment]::GetEnvironmentVariable("Path", "Machine") + ";" + [System.Environment]::GetEnvironmentVariable("Path", "User")
    $npmCmd = Get-Command npm -ErrorAction SilentlyContinue
    if (-not $npmCmd) {
        Write-Host "npm still not on PATH. Close this window, open a new terminal, and re-run run.bat." -ForegroundColor Red
        exit 1
    }
}

# --- 6. Python ---------------------------------------------------------------
Write-Step "Checking for Python 3..."
$pythonCmd = $null
if (Get-Command py -ErrorAction SilentlyContinue) {
    $pythonCmd = @("py", "-3")
} elseif (Get-Command python -ErrorAction SilentlyContinue) {
    $pythonCmd = @("python")
}
if (-not $pythonCmd) {
    Write-Step "Python 3 not found. Installing via winget..."
    winget install --id Python.Python.3.13 --silent --accept-package-agreements --accept-source-agreements | Out-Null
    $env:Path = [System.Environment]::GetEnvironmentVariable("Path", "Machine") + ";" + [System.Environment]::GetEnvironmentVariable("Path", "User")
    if (Get-Command py -ErrorAction SilentlyContinue) {
        $pythonCmd = @("py", "-3")
    } elseif (Get-Command python -ErrorAction SilentlyContinue) {
        $pythonCmd = @("python")
    } else {
        Write-Host "Python was installed but is not yet available on PATH. Re-run run.bat once." -ForegroundColor Red
        exit 1
    }
}
Write-Host "Python command: $($pythonCmd -join ' ')"

# Stop stale hidden app servers BEFORE starting the current project copy.
Write-Step "Stopping old application servers on ports $BackendPort, $FrontendPort and $PythonPort..."
Stop-PortProcess $BackendPort
Stop-PortProcess $FrontendPort
Stop-PortProcess $PythonPort
Start-Sleep -Milliseconds 700

# --- 6. Backend setup ---------------------------------------------------------
Write-Step "Installing backend (Laravel) dependencies..."
Push-Location $BackendDir
Invoke-Composer -ComposerArgs @("install", "--no-interaction", "--optimize-autoloader")

$envPath = Join-Path $BackendDir ".env"
if (-not (Test-Path $envPath)) {
    Write-Step "Creating backend/.env from .env.example..."
    Copy-Item (Join-Path $BackendDir ".env.example") $envPath
    & $phpExe artisan key:generate --ansi
}

Write-Step "Clearing Laravel cached configuration..."
& $phpExe artisan optimize:clear

Write-Step "Running database migrations + seed..."
& $phpExe artisan migrate --seed --force
Pop-Location

# --- 7. Frontend setup ---------------------------------------------------------
Write-Step "Installing frontend (React) dependencies..."
Push-Location $FrontendDir
& npm install
Pop-Location

# --- 8. Launch servers ---------------------------------------------------------
Write-Step "Clearing caches to ensure code updates are applied..."
# تنظيف كاش Laravel
Push-Location $BackendDir
& $phpExe artisan route:clear
& $phpExe artisan config:clear
& $phpExe artisan cache:clear
Pop-Location

# تنظيف كاش Vite المخبأ
if (Test-Path (Join-Path $FrontendDir "node_modules\.vite")) {
    Remove-Item (Join-Path $FrontendDir "node_modules\.vite") -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Step "Starting Python intelligence worker on port $PythonPort..."
$pythonScript = Join-Path $RootDir "python\agent_worker.py"
if ($pythonCmd[0] -eq "py") {
    Start-Process -FilePath "py" -ArgumentList @("-3", $pythonScript) -WorkingDirectory $RootDir -WindowStyle Hidden
} else {
    Start-Process -FilePath "python" -ArgumentList @($pythonScript) -WorkingDirectory $RootDir -WindowStyle Hidden
}

Write-Step "Starting backend (Laravel) on port $BackendPort..."
Start-Process -FilePath $phpExe `
    -ArgumentList @("artisan", "serve", "--host=127.0.0.1", "--port=$BackendPort") `
    -WorkingDirectory $BackendDir `
    -WindowStyle Hidden

Write-Step "Starting frontend (Vite dev server) with Hot Reload..."
# تشغيل Vite بوضع تفاعلي مرئي يضمن ميزة التحديث التلقائي الفوري (HMR) عند حفظ الملفات
Start-Process -FilePath "cmd.exe" `
    -ArgumentList @("/k", "npm", "run", "dev", "--", "--port", "$FrontendPort", "--host", "127.0.0.1", "--force") `
    -WorkingDirectory $FrontendDir

Start-Sleep -Seconds 4
Write-Step "Opening browser..."
Start-Process "http://127.0.0.1:$FrontendPort/login"

Write-Host ""
Write-Host "Backend:  http://127.0.0.1:$BackendPort/api/health" -ForegroundColor Green
Write-Host "Frontend: http://127.0.0.1:$FrontendPort" -ForegroundColor Green
Write-Host "Python:   http://127.0.0.1:$PythonPort/health" -ForegroundColor Green
Write-Host "Default login: admin@local.test / ChangeMe123!" -ForegroundColor Yellow