<#
.SYNOPSIS
  Builds php_redis.dll (PhpRedis) and php_igbinary.dll for the official PHP for
  Windows, NTS and/or thread-safe, from the pinned inputs in toolchain\phpredis.lock.

.DESCRIPTION
  What it does, in order:
    1. Finds Visual Studio Build Tools (vswhere) and checks that cl.exe is a
       compiler PHP accepts for this PHP line (lock line "msvc"). It installs
       nothing: if the compiler is missing it stops and says what to install.
    2. Downloads every file of the lock into <workspace>\_cache\phpredis\ and
       checks its SHA-256 (files already there are checked again and reused).
    3. Unpacks the PHP SDK into <workspace>\toolchain\<sdk name>\, checked file
       by file against its manifest.
    4. Per flavour (nts, ts), in <workspace>\work\phpredis-<redis>-php<php>\<flavour>\:
       a fresh copy of the devel pack, libzstd, igbinary and PhpRedis sources,
       lz4's lib files copied into the PhpRedis source, our config.w32 patch.
       Builds igbinary, then PhpRedis with session, igbinary, LZF, LZ4 and Zstd.
    5. Self-check: loads both DLLs into the matching official php.exe and runs
       scripts\selfcheck.php (no Redis server needed), lists the DLL imports.
    6. Packages one zip per flavour in ...\dist\ with both DLLs, licences,
       THIRD-PARTY-NOTICES.txt,
       a php.ini snippet, BUILDINFO.txt and SHA256SUMS.

  Nothing is installed, no service, no firewall rule, no network server.
  Everything stays under -Workspace (default: the folder that holds this checkout).

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\scripts\build-phpredis.ps1
.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\scripts\build-phpredis.ps1 -Flavour nts
#>
param(
    [string]$Workspace = '',
    [ValidateSet('nts', 'ts')][string[]]$Flavour = @('nts', 'ts'),
    [string]$Lock = ''
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem

$repoRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
if (-not $Workspace) { $Workspace = [IO.Path]::GetFullPath((Join-Path $repoRoot '..')) }
$Workspace = [IO.Path]::GetFullPath($Workspace)
# The PHP SDK's batch files can't handle spaces in paths.
if ($Workspace -match '\s') { throw "The workspace path must not contain spaces: $Workspace" }
if (-not $Lock) { $Lock = Join-Path $repoRoot 'toolchain\phpredis.lock' }
$started = Get-Date

function Step([string]$text) { Write-Host ''; Write-Host "=== $text" -ForegroundColor Cyan }

function Get-Sha256([string]$path) { (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLower() }

# Deletes a folder; Windows refuses while another program has a file open in
# it (an Explorer window, a shell whose current folder is inside), so retry.
function Remove-Folder([string]$path) {
    for ($i = 0; $i -lt 15; $i++) {
        if (-not (Test-Path -LiteralPath $path)) { return }
        try { Remove-Item -Recurse -Force -LiteralPath $path; return } catch { Start-Sleep -Seconds 2 }
    }
    throw "Cannot delete $path. Close any window or program that has a file open in it, then run the build again."
}

# ---------------------------------------------------------------- lock file
$lockSha = Get-Sha256 $Lock
$files = @{}
$patches = @()
$php = $null; $phpCompiler = $null; $phpMsvc = $null; $msvcMin = $null; $msvcMax = $null; $msvcPin = $null; $sdk = $null
foreach ($line in Get-Content -LiteralPath $Lock) {
    $line = $line.Trim()
    if (-not $line -or $line.StartsWith('#')) { continue }
    $f = $line -split '\s+'
    switch ($f[0]) {
        'php'      { $php = $f[1]; $phpCompiler = $f[2] }
        'php-msvc' { $phpMsvc = $f[1] }
        'msvc'     { $msvcMin = [version]$f[1]; $msvcMax = [version]$f[2] }
        'msvc-pin' { $msvcPin = $f[1] }
        'file'     { $files[$f[1]] = @{ Name = $f[2]; Sha = $f[3].ToLower(); Url = $f[4] } }
        'sdk'      { $sdk = @{ Name = $f[1]; Commit = $f[2]; Url = $f[3]; Manifest = (Join-Path $repoRoot $f[4]) } }
        'patch'    { $patches += @{ File = (Join-Path $repoRoot $f[1]); Target = $f[2] } }
        default    { throw "Unknown line in ${Lock}: $line" }
    }
}
foreach ($id in 'php-nts', 'php-ts', 'devel-nts', 'devel-ts', 'redis', 'igbinary', 'lz4', 'zstd') {
    if (-not $files.ContainsKey($id)) { throw "$Lock has no 'file $id' line" }
}
if (-not $php -or -not $msvcMin -or -not $sdk) { throw "$Lock needs php, msvc and sdk lines" }
$redisVersion = ($files['redis'].Name -replace '^redis-', '') -replace '\.tgz$', ''
$igbinaryVersion = ($files['igbinary'].Name -replace '^igbinary-', '') -replace '\.tgz$', ''
$phpLine = ($php -split '\.')[0..1] -join '.'

Write-Host "PhpRedis $redisVersion + igbinary $igbinaryVersion for PHP $php ($phpCompiler x64), flavours: $($Flavour -join ', ')"
Write-Host "Workspace: $Workspace"

# ---------------------------------------------------------------- compiler
Step 'Checking Visual Studio Build Tools'
$vswhere = Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer\vswhere.exe'
$vsMajor = [int]($phpCompiler -replace '^vs', '')
$installHelp = "Install Visual Studio $(if ($vsMajor -eq 17) { '2022' } else { $vsMajor }) Build Tools with the C++ build tools and a Windows SDK (see README.md, 'Build tools'), then run the build again."
if (-not (Test-Path -LiteralPath $vswhere)) { throw "Visual Studio Build Tools not found (no vswhere.exe). $installHelp" }
# One query for path and version: vswhere's -path cannot be combined with -products.
$vsList = (& $vswhere -nologo -utf8 -products * -version "[$vsMajor,$($vsMajor + 1))" -requires Microsoft.VisualStudio.Component.VC.Tools.x86.x64 -format json | Out-String) | ConvertFrom-Json
$vsInfo = @($vsList)[0]
if (-not $vsInfo -or -not $vsInfo.installationPath) { throw "No Visual Studio $vsMajor.x with the C++ x64 build tools found. $installHelp" }
$vsPath = $vsInfo.installationPath
$vsVersion = if ($vsInfo.catalog -and $vsInfo.catalog.productDisplayVersion) { "$($vsInfo.catalog.productDisplayVersion) ($($vsInfo.installationVersion))" } else { "$($vsInfo.installationVersion)" }
$vcvars = Join-Path $vsPath 'VC\Auxiliary\Build\vcvars64.bat'
$probeBat = Join-Path $env:TEMP "phpredis-vsprobe-$PID.bat"
Set-Content -LiteralPath $probeBat -Encoding ASCII -Value @(
    '@echo off',
    "call `"$vcvars`" >nul 2>&1",
    'cl 2>&1',
    'echo SDK=%WindowsSDKVersion%',
    'link 2>&1',
    'exit /b 0'
)
$probe = & $probeBat
Remove-Item -Force -LiteralPath $probeBat
$clLine = $probe | Where-Object { $_ -match 'Compiler Version (\d+\.\d+\.\d+)' } | Select-Object -First 1
if (-not $clLine) { throw "cl.exe did not run from $vcvars. $installHelp" }
$null = $clLine -match 'Compiler Version (\d+\.\d+\.\d+(\.\d+)?)'
$clVersion = $Matches[1]
$linkVersion = (($probe | Where-Object { $_ -match 'Linker Version (\S+)' } | Select-Object -First 1) -replace '.*Linker Version (\S+).*', '$1')
$sdkVersion = (($probe | Where-Object { $_ -match '^SDK=' } | Select-Object -First 1) -replace '^SDK=', '').Trim().TrimEnd('\')
$clShort = [version](($clVersion -split '\.')[0..1] -join '.')
Write-Host "Visual Studio $vsVersion at $vsPath"
Write-Host "cl.exe $clVersion, link.exe $linkVersion, Windows SDK $sdkVersion"
if ($clShort -lt $msvcMin -or $clShort -gt $msvcMax) {
    throw "cl.exe $clVersion is not a compiler PHP calls $phpCompiler ($msvcMin to $msvcMax): PHP would refuse the DLLs. $installHelp"
}
if ($msvcPin -and $clVersion -ne $msvcPin) {
    throw "cl.exe is $clVersion but toolchain\phpredis.lock pins $msvcPin. Change the compiler only together with the lock."
}
if (-not $sdkVersion) { throw "No Windows SDK found by vcvars64.bat. $installHelp" }
if ($phpMsvc -and $clShort -ne [version]$phpMsvc) {
    Write-Warning "PHP $php itself was built with cl.exe $phpMsvc; this build uses $clVersion. PHP accepts it, but the closest match is the same minor version."
}

# ---------------------------------------------------------------- downloads
Step 'Downloading and checking the pinned files'
$cache = Join-Path $Workspace '_cache\phpredis'
New-Item -ItemType Directory -Force -Path $cache | Out-Null
function Get-Pinned([hashtable]$entry) {
    $target = Join-Path $cache $entry.Name
    if ((Test-Path -LiteralPath $target) -and (Get-Sha256 $target) -eq $entry.Sha) { Write-Host "  ok (cached)  $($entry.Name)"; return $target }
    Write-Host "  downloading  $($entry.Url)"
    Invoke-WebRequest -UseBasicParsing -Uri $entry.Url -OutFile "$target.part"
    $actual = Get-Sha256 "$target.part"
    if ($actual -ne $entry.Sha) {
        Remove-Item -Force -LiteralPath "$target.part"
        throw "SHA-256 mismatch for $($entry.Name): expected $($entry.Sha), got $actual. Nothing was used."
    }
    Move-Item -Force -LiteralPath "$target.part" -Destination $target
    Write-Host "  ok           $($entry.Name)"
    return $target
}
$archives = @{}
foreach ($id in $files.Keys | Sort-Object) { $archives[$id] = Get-Pinned $files[$id] }

# ---------------------------------------------------------------- PHP SDK
Step "PHP SDK $($sdk.Name)"
$sdkDir = Join-Path $Workspace "toolchain\$($sdk.Name)-$($sdk.Commit.Substring(0, 8))"
$sdkMarker = Join-Path $sdkDir '.verified-by-build-phpredis'
$manifestSha = Get-Sha256 $sdk.Manifest
if ((Test-Path -LiteralPath $sdkMarker) -and ((Get-Content -LiteralPath $sdkMarker -Raw).Trim() -eq $manifestSha)) {
    Write-Host "  ok (checked before)  $sdkDir"
} else {
    $sdkZip = Join-Path $cache "$($sdk.Name).zip"
    if (-not (Test-Path -LiteralPath $sdkZip)) {
        Write-Host "  downloading  $($sdk.Url)"
        Invoke-WebRequest -UseBasicParsing -Uri $sdk.Url -OutFile "$sdkZip.part"
        Move-Item -Force -LiteralPath "$sdkZip.part" -Destination $sdkZip
    }
    $staging = "$sdkDir.extract"
    Remove-Folder $staging
    [IO.Compression.ZipFile]::ExtractToDirectory($sdkZip, $staging)
    $top = @(Get-ChildItem -LiteralPath $staging -Directory)
    if ($top.Count -ne 1) { throw "Unexpected layout of $sdkZip" }
    $root = $top[0].FullName
    $expected = @{}
    foreach ($m in Get-Content -LiteralPath $sdk.Manifest) {
        if ($m -match '^([0-9a-f]{64})\s+\*?(.+)$') { $expected[$Matches[2].Replace('/', '\')] = $Matches[1] }
    }
    $seen = 0
    foreach ($file in Get-ChildItem -LiteralPath $root -Recurse -File -Force) {
        $rel = $file.FullName.Substring($root.Length + 1)
        if (-not $expected.ContainsKey($rel)) { Remove-Folder $staging; Remove-Item -Force $sdkZip; throw "PHP SDK zip holds a file that is not in $($sdk.Name) at $($sdk.Commit): $rel. Deleted the download." }
        if ((Get-Sha256 $file.FullName) -ne $expected[$rel]) { Remove-Folder $staging; Remove-Item -Force $sdkZip; throw "PHP SDK file differs from $($sdk.Name) at $($sdk.Commit): $rel. Deleted the download." }
        $seen++
    }
    if ($seen -ne $expected.Count) { Remove-Folder $staging; throw "PHP SDK zip has $seen of the $($expected.Count) files of $($sdk.Name)" }
    Remove-Folder $sdkDir
    Move-Item -LiteralPath $root -Destination $sdkDir
    Remove-Folder $staging
    Set-Content -LiteralPath $sdkMarker -Value $manifestSha -Encoding ASCII
    Write-Host "  ok: all $seen files match $($sdk.Name) at $($sdk.Commit)"
    Write-Host "  zip SHA-256 (for the record): $(Get-Sha256 $sdkZip)"
}
$sdkTools = Join-Path $sdkDir 'msys2\usr\bin'

# ---------------------------------------------------------------- build
$tar = Join-Path $env:SystemRoot 'System32\tar.exe'
if (-not (Test-Path -LiteralPath $tar)) { throw "$tar not found (Windows 10 1803 or newer has it)" }
$workRoot = Join-Path $Workspace "work\phpredis-$redisVersion-php$php"
$dist = Join-Path $workRoot 'dist'
New-Item -ItemType Directory -Force -Path $workRoot | Out-Null
Remove-Folder $dist
New-Item -ItemType Directory -Force -Path $dist | Out-Null

# Unpacks a .tgz / .tar.gz whose single top folder becomes $dest.
function Expand-Tarball([string]$archive, [string]$dest) {
    $tmp = "$dest.extract"
    Remove-Folder $tmp
    New-Item -ItemType Directory -Force -Path $tmp | Out-Null
    & $tar -xzf $archive -C $tmp
    if ($LASTEXITCODE -ne 0) { throw "Unpacking $archive failed ($LASTEXITCODE)" }
    $top = @(Get-ChildItem -LiteralPath $tmp -Directory)
    if ($top.Count -ne 1) { throw "Unexpected layout of $archive" }
    Move-Item -LiteralPath $top[0].FullName -Destination $dest
    Remove-Folder $tmp
}

# Runs a batch file inside the PHP SDK shell (VS environment + SDK tools).
function Invoke-SdkTask([string]$taskFile, [string]$log) {
    $starter = Join-Path $sdkDir 'phpsdk-starter.bat'
    # The starter can't take a quoted task path (no spaces, checked above).
    $runner = [IO.Path]::ChangeExtension($taskFile, '.run.bat')
    Set-Content -LiteralPath $runner -Encoding ASCII -Value @(
        '@echo off',
        "call `"$starter`" -c $phpCompiler -a x64 -t $taskFile > `"$log`" 2>&1",
        'exit /b %errorlevel%'
    )
    & $runner
    $rc = $LASTEXITCODE
    if ($rc -ne 0) {
        Get-Content -LiteralPath $log -Tail 40 | ForEach-Object { Write-Host "  | $_" }
        throw "Build step failed ($rc). Full log: $log"
    }
}

$results = @()
foreach ($fl in $Flavour) {
    Step "Building the $($fl.ToUpper()) flavour"
    $fd = Join-Path $workRoot $fl
    Remove-Folder $fd
    New-Item -ItemType Directory -Force -Path $fd | Out-Null
    $logs = Join-Path $fd 'logs'
    New-Item -ItemType Directory -Force -Path $logs | Out-Null

    # Fresh devel pack: configure writes into it (config.pickle.h, lib\).
    $tmp = Join-Path $fd 'devel.extract'
    [IO.Compression.ZipFile]::ExtractToDirectory($archives["devel-$fl"], $tmp)
    Move-Item -LiteralPath (@(Get-ChildItem -LiteralPath $tmp -Directory))[0].FullName -Destination (Join-Path $fd 'devel')
    Remove-Folder $tmp
    [IO.Compression.ZipFile]::ExtractToDirectory($archives["php-$fl"], (Join-Path $fd 'php'))
    [IO.Compression.ZipFile]::ExtractToDirectory($archives['zstd'], (Join-Path $fd 'deps'))
    Expand-Tarball $archives['igbinary'] (Join-Path $fd 'igbinary')
    Expand-Tarball $archives['redis'] (Join-Path $fd 'redis')
    Expand-Tarball $archives['lz4'] (Join-Path $fd 'lz4')
    $lz4Dir = Join-Path $fd 'redis\liblz4'
    New-Item -ItemType Directory -Force -Path $lz4Dir | Out-Null
    foreach ($n in 'lz4.c', 'lz4.h', 'lz4hc.c', 'lz4hc.h', 'LICENSE') { Copy-Item -LiteralPath (Join-Path $fd "lz4\lib\$n") -Destination $lz4Dir }

    foreach ($p in $patches) {
        $dir = Join-Path $fd $p.Target
        & (Join-Path $sdkTools 'patch.exe') --binary --dry-run -p1 -d $dir -i $p.File | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "$($p.File) does not apply to $($p.Target)" }
        & (Join-Path $sdkTools 'patch.exe') --binary -p1 -d $dir -i $p.File | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "Applying $($p.File) failed" }
        Write-Host "  patched $($p.Target) with $(Split-Path -Leaf $p.File)"
    }

    $phpize = Join-Path $fd 'devel\phpize.bat'
    $deps = Join-Path $fd 'deps'
    # /Brepro: no time stamps in the objects and DLLs, so a rebuild of the same
    # inputs in the same folder gives the same bytes. Passed in _CL_ / _LINK_,
    # not CL / LINK: PHP's Makefile has a macro LINK=link.exe, and nmake puts
    # it into the environment, where link.exe would read it as an input file.
    $common = @(
        '@echo off',
        'set CL=',
        'set LINK=',
        'set _CL_=/Brepro',
        'set _LINK_=/Brepro',
        'cd /d "%~dp0"'
    )

    Write-Host '  igbinary ...'
    $task = Join-Path $fd 'igbinary\build-task.bat'
    Set-Content -LiteralPath $task -Encoding ASCII -Value ($common + @(
        "call `"$phpize`" || exit /b 1",
        "call configure.bat --enable-igbinary --with-php-build=`"$deps`" || exit /b 1",
        'nmake /nologo || exit /b 1'
    ))
    Invoke-SdkTask $task (Join-Path $logs 'igbinary.log')
    $igDll = Get-ChildItem -LiteralPath (Join-Path $fd 'igbinary') -Recurse -Filter 'php_igbinary.dll' | Select-Object -First 1
    if (-not $igDll) { throw "php_igbinary.dll was not built; see $logs\igbinary.log" }
    Copy-Item -LiteralPath ($igDll.FullName -replace '\.dll$', '.lib') -Destination (Join-Path $fd 'devel\lib')

    Write-Host '  PhpRedis ...'
    $task = Join-Path $fd 'redis\build-task.bat'
    $configure = "--enable-redis --enable-redis-session --enable-redis-igbinary --enable-redis-lzf --enable-redis-lz4 --enable-redis-zstd --with-php-build=`"$deps`""
    Set-Content -LiteralPath $task -Encoding ASCII -Value ($common + @(
        "call `"$phpize`" || exit /b 1",
        "call configure.bat $configure || exit /b 1",
        'nmake /nologo || exit /b 1',
        'for /r %%f in (php_redis.dll) do if exist "%%f" dumpbin /nologo /dependents "%%f" > imports.txt'
    ))
    Invoke-SdkTask $task (Join-Path $logs 'redis.log')
    $redisDll = Get-ChildItem -LiteralPath (Join-Path $fd 'redis') -Recurse -Filter 'php_redis.dll' | Select-Object -First 1
    if (-not $redisDll) { throw "php_redis.dll was not built; see $logs\redis.log" }
    # Only configure's own 'WARNING: ...' lines; compiler warnings (lower-case 'warning Cnnnn') stay in the log.
    foreach ($w in Select-String -LiteralPath (Join-Path $logs 'redis.log') -Pattern '^\s*WARNING\b' -CaseSensitive) { Write-Warning "configure: $($w.Line.Trim())" }

    # Imports: zstd and lz4 must be inside the DLL, and it must use this flavour's PHP.
    $imports = @(Get-Content -LiteralPath (Join-Path $fd 'redis\imports.txt') | ForEach-Object { $_.Trim() } | Where-Object { $_ -match '^\S+\.dll$' })
    $phpDll = if ($fl -eq 'ts') { 'php8ts.dll' } else { 'php8.dll' }
    if ($imports -notcontains $phpDll) { throw "php_redis.dll does not import $phpDll (imports: $($imports -join ', '))" }
    if ($imports -notcontains 'php_igbinary.dll') { throw "php_redis.dll does not import php_igbinary.dll (imports: $($imports -join ', '))" }
    foreach ($i in $imports) {
        if ($i -match '(?i)zstd|lz4|lzf') { throw "php_redis.dll needs $i at run time; compression must be linked in" }
        if ($i -notmatch "^(?i)($([regex]::Escape($phpDll))|php_igbinary\.dll|kernel32\.dll|ws2_32\.dll|vcruntime140(_1)?\.dll|api-ms-win-crt-[a-z0-9-]+\.dll)$") {
            Write-Warning "php_redis.dll imports $i (not expected, but not an error)"
        }
    }
    Write-Host "  imports: $($imports -join ', ')"

    Step "Self-check of the $($fl.ToUpper()) DLLs in the official PHP $php"
    $phpExe = Join-Path $fd 'php\php.exe'
    $ext = Join-Path $fd 'php\ext'
    Copy-Item -LiteralPath $igDll.FullName, $redisDll.FullName -Destination $ext
    $check = & $phpExe -n -d "extension_dir=$ext" -d extension=igbinary -d extension=redis (Join-Path $PSScriptRoot 'selfcheck.php') $fl $redisVersion $igbinaryVersion
    $check | ForEach-Object { Write-Host "  $_" }
    if ($LASTEXITCODE -ne 0) { throw "Self-check failed for $fl" }

    # Package
    $name = "php_redis-$redisVersion-igbinary-$igbinaryVersion-$phpLine-$fl-$phpCompiler-x64"
    $pkg = Join-Path $dist $name
    New-Item -ItemType Directory -Force -Path (Join-Path $pkg 'licenses') | Out-Null
    Copy-Item -LiteralPath $redisDll.FullName, $igDll.FullName -Destination $pkg
    Copy-Item -LiteralPath (Join-Path $fd 'redis\LICENSE') -Destination (Join-Path $pkg 'licenses\phpredis-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'redis\liblzf\LICENSE') -Destination (Join-Path $pkg 'licenses\liblzf-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'igbinary\COPYING') -Destination (Join-Path $pkg 'licenses\igbinary-COPYING.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'lz4\lib\LICENSE') -Destination (Join-Path $pkg 'licenses\lz4-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'deps\LICENSE') -Destination (Join-Path $pkg 'licenses\zstd-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'deps\COPYING') -Destination (Join-Path $pkg 'licenses\zstd-COPYING.txt')
    # Which licence covers which part, and the PHP License acknowledgement.
    Copy-Item -LiteralPath (Join-Path $repoRoot 'THIRD-PARTY-NOTICES.md') -Destination (Join-Path $pkg 'THIRD-PARTY-NOTICES.txt')
    Set-Content -LiteralPath (Join-Path $pkg 'php.ini-snippet.txt') -Encoding ASCII -Value @(
        '; Copy php_igbinary.dll and php_redis.dll into PHP''s ext folder, then add',
        '; these lines to php.ini. igbinary must be loaded before redis.',
        'extension=igbinary',
        'extension=redis'
    )
    Set-Content -LiteralPath (Join-Path $pkg 'BUILDINFO.txt') -Encoding ASCII -Value @(
        "PhpRedis $redisVersion with igbinary $igbinaryVersion, LZF, LZ4 and Zstd",
        "For PHP $phpLine x64 $(if ($fl -eq 'ts') { 'thread-safe (TS)' } else { 'non-thread-safe (NTS)' }), $phpCompiler; checked with official PHP $php",
        "Configure: $configure",
        "Compiler: cl.exe $clVersion, link.exe $linkVersion, Windows SDK $sdkVersion, Visual Studio $vsVersion",
        "PHP SDK: $($sdk.Name) ($($sdk.Commit))",
        "toolchain/phpredis.lock sha256: $lockSha",
        "Imports of php_redis.dll: $($imports -join ', ')",
        "Built: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-dd HH:mm')) UTC"
    )
    $zip = Join-Path $dist "$name.zip"
    # The zip holds the folder itself, so unpacking it gives <name>\php_redis.dll etc.:
    # the same paths SHA256SUMS lists, and NTS and TS can be unpacked side by side.
    # Written with .NET rather than Compress-Archive, which in Windows PowerShell 5.1
    # stores 'licenses\x' with a backslash that other unzip tools keep in the name.
    if (Test-Path -LiteralPath $zip) { Remove-Item -Force -LiteralPath $zip }
    $archive = [IO.Compression.ZipFile]::Open($zip, [IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($f in Get-ChildItem -LiteralPath $pkg -Recurse -File | Sort-Object FullName) {
            $entry = "$name/" + $f.FullName.Substring($pkg.Length + 1).Replace('\', '/')
            $null = [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($archive, $f.FullName, $entry, [IO.Compression.CompressionLevel]::Optimal)
        }
    } finally {
        $archive.Dispose()
    }
    $results += [pscustomobject]@{ Flavour = $fl; Folder = $pkg; Zip = $zip }
}

# ---------------------------------------------------------------- checksums
$sums = foreach ($f in Get-ChildItem -LiteralPath $dist -Recurse -File -Include '*.dll', '*.zip' | Sort-Object FullName) {
    "$(Get-Sha256 $f.FullName)  $($f.FullName.Substring($dist.Length + 1).Replace('\', '/'))"
}
Set-Content -LiteralPath (Join-Path $dist 'SHA256SUMS') -Value $sums -Encoding ASCII

Step 'Done'
foreach ($r in $results) { Write-Host "$($r.Flavour.ToUpper()): $($r.Zip)" }
Write-Host "Checksums: $(Join-Path $dist 'SHA256SUMS')"
Write-Host ("Time: {0:mm\:ss}" -f ((Get-Date) - $started))
