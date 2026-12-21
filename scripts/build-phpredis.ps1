<#
.SYNOPSIS
  Builds php_redis.dll (PhpRedis, with and without igbinary) and php_igbinary.dll
  for the official PHP for Windows, NTS and/or thread-safe, from the pinned
  inputs in toolchain\phpredis.lock.

.DESCRIPTION
  What it does, in order:
    1. Finds Visual Studio Build Tools (vswhere) and checks that cl.exe is a
       compiler PHP accepts for this PHP line (lock line "msvc"). It installs
       nothing: if the compiler is missing it stops and says what to install.
    2. Downloads every file of the lock into <workspace>\_cache\phpredis\ and
       checks its SHA-256 (files already there are checked again and reused).
    3. Unpacks the PHP SDK into <workspace>\toolchain\<sdk name>\, checked file
       by file against its manifest.
    4. Fetches the PhpRedis, liblzf and igbinary sources with git from their
       GitHub repositories at the pinned commits (lock lines "git"), checks
       that each release tag still points there and that the exported files
       match the pinned tree SHA-256.
    5. Per flavour (nts, ts), in <workspace>\work\phpredis-<redis>-php<php>\<flavour>\:
       fresh copies of the devel pack, libzstd and the sources, lz4's lib files
       copied into the PhpRedis source, our config.w32 patch. Builds igbinary,
       then PhpRedis twice: with igbinary, LZF, LZ4 and Zstd, and without
       igbinary (compression only, loads on its own).
    6. Self-check: loads each variant into the matching official php.exe and
       runs scripts\selfcheck.php (no Redis server needed), lists the imports.
    7. Packages one zip per flavour and variant in ...\dist\ with the DLLs,
       licences, THIRD-PARTY-NOTICES.txt, a php.ini snippet, BUILDINFO.txt,
       and SHA256SUMS for all of them.

  Needs git (Git for Windows, or the git that comes with SourceTree).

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
$gits = @{}
$submodules = @()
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
        'git'      { $gits[$f[1]] = @{ Id = $f[1]; Url = $f[2]; Tag = $f[3]; Commit = $f[4].ToLower(); Tree = $f[5].ToLower() } }
        'submodule' { $submodules += @{ Parent = $f[1]; Path = $f[2]; Child = $f[3] } }
        default    { throw "Unknown line in ${Lock}: $line" }
    }
}
foreach ($id in 'php-nts', 'php-ts', 'devel-nts', 'devel-ts', 'lz4', 'zstd') {
    if (-not $files.ContainsKey($id)) { throw "$Lock has no 'file $id' line" }
}
foreach ($id in 'redis', 'igbinary', 'liblzf') {
    if (-not $gits.ContainsKey($id)) { throw "$Lock has no 'git $id' line" }
    if ($gits[$id].Commit -notmatch '^[0-9a-f]{40}$' -or $gits[$id].Tree -notmatch '^[0-9a-f]{64}$') { throw "$Lock 'git $id' needs a 40-hex commit and a 64-hex tree SHA-256" }
}
if (-not $php -or -not $msvcMin -or -not $sdk) { throw "$Lock needs php, msvc and sdk lines" }
$redisVersion = $gits['redis'].Tag
$igbinaryVersion = $gits['igbinary'].Tag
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

# ---------------------------------------------------------------- sources (git)
Step 'Fetching the sources from GitHub at the pinned commits'
$tar = Join-Path $env:SystemRoot 'System32\tar.exe'
if (-not (Test-Path -LiteralPath $tar)) { throw "$tar not found (Windows 10 1803 or newer has it)" }
$gitExe = (Get-Command git.exe -ErrorAction SilentlyContinue | Select-Object -First 1).Source
if (-not $gitExe) {
    foreach ($c in @("$env:ProgramFiles\Git\cmd\git.exe", "$env:LOCALAPPDATA\Programs\Git\cmd\git.exe", "$env:LOCALAPPDATA\Atlassian\SourceTree\git_local\cmd\git.exe", "$env:LOCALAPPDATA\Atlassian\SourceTree\git_local\bin\git.exe")) {
        if (Test-Path -LiteralPath $c) { $gitExe = $c; break }
    }
}
if (-not $gitExe) { throw 'git.exe not found. Install Git for Windows (or SourceTree, which brings its own git) and run the build again.' }
Write-Host "  git: $gitExe ($((& $gitExe --version) -join ' '))"
# Runs git with settings that keep file bytes exactly as committed.
# Windows PowerShell 5.1 turns a native program's stderr lines into errors,
# which 'Stop' would make fatal, so this function uses 'Continue'.
function Invoke-Git {
    $ErrorActionPreference = 'Continue'
    $out = @(& $gitExe -c core.autocrlf=false -c core.eol=lf -c advice.detachedHead=false @args 2>&1 | ForEach-Object { "$_" })
    if ($LASTEXITCODE -ne 0) { throw "git $($args -join ' ') failed: $($out -join ' ')" }
    return $out
}
function Test-GitCommit([string]$repo, [string]$commit) {
    $ErrorActionPreference = 'Continue'
    $null = & $gitExe -C $repo cat-file -e "$commit^{commit}" 2>&1
    return ($LASTEXITCODE -eq 0)
}
# SHA-256 over the sorted list of "<sha256>  <path>" lines of every file in a
# folder: one value for a whole source tree, independent of git and of the zip
# or tar format. toolchain/phpredis.lock pins it per repository.
function Get-TreeSha256([string]$root) {
    $lines = [Collections.Generic.List[string]]::new()
    foreach ($f in Get-ChildItem -LiteralPath $root -Recurse -File -Force) {
        $lines.Add($f.FullName.Substring($root.Length + 1).Replace('\', '/'))
    }
    $paths = $lines.ToArray()
    [Array]::Sort($paths, [StringComparer]::Ordinal)
    $text = [Text.StringBuilder]::new()
    foreach ($p in $paths) { [void]$text.Append("$(Get-Sha256 (Join-Path $root $p))  $p`n") }
    $bytes = [Text.UTF8Encoding]::new($false).GetBytes($text.ToString())
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash($bytes)) -replace '-', '').ToLower() } finally { $sha.Dispose() }
}
$srcRoot = Join-Path $Workspace "work\phpredis-$redisVersion-php$php\src"
Remove-Folder $srcRoot
New-Item -ItemType Directory -Force -Path $srcRoot | Out-Null
$sources = @{}
foreach ($id in $gits.Keys | Sort-Object) {
    $g = $gits[$id]
    $repo = Join-Path $cache "git\$id"
    if (-not (Test-Path -LiteralPath (Join-Path $repo '.git'))) {
        New-Item -ItemType Directory -Force -Path $repo | Out-Null
        Invoke-Git -C $repo init --quiet | Out-Null
    }
    # The release tag must still point to the pinned commit.
    if ($g.Tag -ne '-') {
        $remote = @(Invoke-Git ls-remote $g.Url "refs/tags/$($g.Tag)" "refs/tags/$($g.Tag)^{}")
        $peeled = ($remote | Where-Object { $_ -match "refs/tags/$([regex]::Escape($g.Tag))\^\{\}$" } | Select-Object -First 1)
        if (-not $peeled) { $peeled = ($remote | Where-Object { $_ -match "refs/tags/$([regex]::Escape($g.Tag))$" } | Select-Object -First 1) }
        if (-not $peeled) { throw "$($g.Url) has no tag $($g.Tag)" }
        $tagCommit = ($peeled -split '\s+')[0].ToLower()
        if ($tagCommit -ne $g.Commit) { throw "Tag $($g.Tag) of $($g.Url) now points to $tagCommit, but the lock pins $($g.Commit). Nothing was built." }
    }
    if (-not (Test-GitCommit $repo $g.Commit)) {
        Write-Host "  fetching     $($g.Url) $($g.Commit)"
        Invoke-Git -C $repo fetch --quiet --depth 1 $g.Url $g.Commit | Out-Null
    }
    $resolved = (Invoke-Git -C $repo rev-parse --verify "$($g.Commit)^{commit}" | Select-Object -First 1).Trim()
    if ($resolved -ne $g.Commit) { throw "git resolved $($g.Commit) of $($g.Url) to $resolved" }
    $tarFile = Join-Path $srcRoot "$id.tar"
    Invoke-Git -C $repo archive --format=tar "--output=$tarFile" $g.Commit | Out-Null
    $dest = Join-Path $srcRoot $id
    New-Item -ItemType Directory -Force -Path $dest | Out-Null
    & $tar -xf $tarFile -C $dest
    if ($LASTEXITCODE -ne 0) { throw "Unpacking the $id sources failed ($LASTEXITCODE)" }
    Remove-Item -Force -LiteralPath $tarFile
    $treeSha = Get-TreeSha256 $dest
    if ($treeSha -ne $g.Tree) { throw "The $id sources at $($g.Commit) have tree SHA-256 $treeSha, but the lock pins $($g.Tree). Nothing was built." }
    $sources[$id] = $dest
    Write-Host "  ok           $id $(if ($g.Tag -ne '-') { $g.Tag + ' ' })$($g.Commit.Substring(0, 12)) (tree $($treeSha.Substring(0, 12)))"
}
# A submodule (liblzf in PhpRedis) must be the commit the parent pins.
foreach ($sm in $submodules) {
    $p = $gits[$sm.Parent]
    $line = (Invoke-Git -C (Join-Path $cache "git\$($sm.Parent)") ls-tree $p.Commit $sm.Path | Select-Object -First 1)
    if ($line -notmatch "^160000 commit ([0-9a-f]{40})\s") { throw "$($sm.Path) is not a submodule of $($sm.Parent) at $($p.Commit)" }
    if ($Matches[1] -ne $gits[$sm.Child].Commit) { throw "$($sm.Parent) at $($p.Commit) pins $($sm.Path) at $($Matches[1]), but the lock has $($gits[$sm.Child].Commit)" }
    $target = Join-Path $sources[$sm.Parent] $sm.Path
    Remove-Folder $target
    Copy-Item -Recurse -LiteralPath $sources[$sm.Child] -Destination $target
    Write-Host "  ok           $($sm.Path) in $($sm.Parent) is $($sm.Child) $($Matches[1].Substring(0, 12))"
}
# The version in the source must be the tag's.
$hdr = Get-Content -LiteralPath (Join-Path $sources['redis'] 'php_redis.h') -Raw
if ($hdr -notmatch '#define\s+PHP_REDIS_VERSION\s+"([^"]+)"' -or $Matches[1] -ne $redisVersion) { throw "php_redis.h does not say version $redisVersion" }
$hdr = Get-Content -LiteralPath (Join-Path $sources['igbinary'] 'src\php7\igbinary.h') -Raw
if ($hdr -notmatch '#define\s+PHP_IGBINARY_VERSION\s+"([^"]+)"' -or $Matches[1] -ne $igbinaryVersion) { throw "src\php7\igbinary.h does not say version $igbinaryVersion" }

# ---------------------------------------------------------------- build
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

# Packages one variant: DLLs, licences, notices, php.ini snippet, BUILDINFO, zip.
function New-Package([string]$name, [string[]]$dlls, [bool]$withIgbinary, [string]$configure, [string[]]$imports, [string]$fl, [string]$fd) {
    $pkg = Join-Path $dist $name
    New-Item -ItemType Directory -Force -Path (Join-Path $pkg 'licenses') | Out-Null
    Copy-Item -LiteralPath $dlls -Destination $pkg
    Copy-Item -LiteralPath (Join-Path $sources['redis'] 'LICENSE') -Destination (Join-Path $pkg 'licenses\phpredis-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $sources['liblzf'] 'LICENSE') -Destination (Join-Path $pkg 'licenses\liblzf-LICENSE.txt')
    if ($withIgbinary) { Copy-Item -LiteralPath (Join-Path $sources['igbinary'] 'COPYING') -Destination (Join-Path $pkg 'licenses\igbinary-COPYING.txt') }
    Copy-Item -LiteralPath (Join-Path $fd 'lz4\lib\LICENSE') -Destination (Join-Path $pkg 'licenses\lz4-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'deps\LICENSE') -Destination (Join-Path $pkg 'licenses\zstd-LICENSE.txt')
    Copy-Item -LiteralPath (Join-Path $fd 'deps\COPYING') -Destination (Join-Path $pkg 'licenses\zstd-COPYING.txt')
    # Which licence covers which part, and the PHP License acknowledgement.
    Copy-Item -LiteralPath (Join-Path $repoRoot 'THIRD-PARTY-NOTICES.md') -Destination (Join-Path $pkg 'THIRD-PARTY-NOTICES.txt')
    $snippet = if ($withIgbinary) {
        @('; Copy php_igbinary.dll and php_redis.dll into PHP''s ext folder, then add',
          '; these lines to php.ini. igbinary must be loaded before redis.',
          'extension=igbinary',
          'extension=redis')
    } else {
        @('; Copy php_redis.dll into PHP''s ext folder, then add this line to php.ini.',
          '; This build has no igbinary support and needs no other extension DLL.',
          'extension=redis')
    }
    Set-Content -LiteralPath (Join-Path $pkg 'php.ini-snippet.txt') -Encoding ASCII -Value $snippet
    $r = $gits['redis']; $l = $gits['liblzf']; $i = $gits['igbinary']
    $info = @(
        $(if ($withIgbinary) { "PhpRedis $redisVersion with igbinary $igbinaryVersion, LZF, LZ4 and Zstd" } else { "PhpRedis $redisVersion with LZF, LZ4 and Zstd (no igbinary)" }),
        "For PHP $phpLine x64 $(if ($fl -eq 'ts') { 'thread-safe (TS)' } else { 'non-thread-safe (NTS)' }), $phpCompiler; checked with official PHP $php",
        "PhpRedis source: $($r.Url) tag $($r.Tag), commit $($r.Commit), tree sha256 $($r.Tree)",
        "liblzf source: $($l.Url) commit $($l.Commit) (PhpRedis's submodule), tree sha256 $($l.Tree)"
    )
    if ($withIgbinary) { $info += "igbinary source: $($i.Url) tag $($i.Tag), commit $($i.Commit), tree sha256 $($i.Tree)" }
    $info += @(
        "LZ4: $($files['lz4'].Name) sha256 $($files['lz4'].Sha); Zstd: $($files['zstd'].Name) sha256 $($files['zstd'].Sha)",
        "Configure: $configure",
        "Compiler: cl.exe $clVersion, link.exe $linkVersion, Windows SDK $sdkVersion, Visual Studio $vsVersion",
        "PHP SDK: $($sdk.Name) ($($sdk.Commit))",
        "toolchain/phpredis.lock sha256: $lockSha",
        "Imports of php_redis.dll: $($imports -join ', ')",
        "Built: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-dd HH:mm')) UTC"
    )
    Set-Content -LiteralPath (Join-Path $pkg 'BUILDINFO.txt') -Encoding ASCII -Value $info
    $zip = Join-Path $dist "$name.zip"
    # The zip holds the folder itself, so unpacking it gives <name>\php_redis.dll etc.:
    # the same paths SHA256SUMS lists, and the zips can be unpacked side by side.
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
    return $zip
}

# Builds php_redis.dll in $srcDir against the devel pack $devel, checks its imports.
function Build-PhpRedis([string]$srcDir, [string]$devel, [bool]$withIgbinary, [string]$log, [string]$fl, [string]$fd) {
    $phpize = Join-Path $devel 'phpize.bat'
    $deps = Join-Path $fd 'deps'
    $configure = "--enable-redis --enable-redis-session $(if ($withIgbinary) { '--enable-redis-igbinary' } else { '--disable-redis-igbinary' }) --enable-redis-lzf --enable-redis-lz4 --enable-redis-zstd --with-php-build=`"$deps`""
    $task = Join-Path $srcDir 'build-task.bat'
    Set-Content -LiteralPath $task -Encoding ASCII -Value ($common + @(
        "call `"$phpize`" || exit /b 1",
        "call configure.bat $configure || exit /b 1",
        'nmake /nologo || exit /b 1',
        'for /r %%f in (php_redis.dll) do if exist "%%f" dumpbin /nologo /dependents "%%f" > imports.txt'
    ))
    Invoke-SdkTask $task $log
    $dll = Get-ChildItem -LiteralPath $srcDir -Recurse -Filter 'php_redis.dll' | Select-Object -First 1
    if (-not $dll) { throw "php_redis.dll was not built; see $log" }
    # Only configure's own 'WARNING: ...' lines; compiler warnings (lower-case 'warning Cnnnn') stay in the log.
    foreach ($w in Select-String -LiteralPath $log -Pattern '^\s*WARNING\b' -CaseSensitive) { Write-Warning "configure: $($w.Line.Trim())" }

    # Imports: zstd and lz4 must be inside the DLL, it must use this flavour's PHP,
    # and it imports php_igbinary.dll exactly when built with igbinary.
    $imports = @(Get-Content -LiteralPath (Join-Path $srcDir 'imports.txt') | ForEach-Object { $_.Trim() } | Where-Object { $_ -match '^\S+\.dll$' })
    $phpDll = if ($fl -eq 'ts') { 'php8ts.dll' } else { 'php8.dll' }
    if ($imports -notcontains $phpDll) { throw "php_redis.dll does not import $phpDll (imports: $($imports -join ', '))" }
    if ($withIgbinary -and $imports -notcontains 'php_igbinary.dll') { throw "php_redis.dll does not import php_igbinary.dll (imports: $($imports -join ', '))" }
    if (-not $withIgbinary -and $imports -contains 'php_igbinary.dll') { throw "php_redis.dll without igbinary still imports php_igbinary.dll" }
    foreach ($i in $imports) {
        if ($i -match '(?i)zstd|lz4|lzf') { throw "php_redis.dll needs $i at run time; compression must be linked in" }
        if ($i -notmatch "^(?i)($([regex]::Escape($phpDll))|php_igbinary\.dll|kernel32\.dll|ws2_32\.dll|vcruntime140(_1)?\.dll|api-ms-win-crt-[a-z0-9-]+\.dll)$") {
            Write-Warning "php_redis.dll imports $i (not expected, but not an error)"
        }
    }
    Write-Host "  imports: $($imports -join ', ')"
    return [pscustomobject]@{ Dll = $dll.FullName; Imports = $imports; Configure = $configure }
}

# Fresh devel pack: configure writes into it (config.pickle.h, lib\), so every
# build gets its own copy.
function New-DevelPack([string]$fl, [string]$dest) {
    $tmp = "$dest.extract"
    Remove-Folder $tmp
    [IO.Compression.ZipFile]::ExtractToDirectory($archives["devel-$fl"], $tmp)
    Move-Item -LiteralPath (@(Get-ChildItem -LiteralPath $tmp -Directory))[0].FullName -Destination $dest
    Remove-Folder $tmp
}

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

$results = @()
foreach ($fl in $Flavour) {
    Step "Building the $($fl.ToUpper()) flavour"
    $fd = Join-Path $workRoot $fl
    Remove-Folder $fd
    New-Item -ItemType Directory -Force -Path $fd | Out-Null
    $logs = Join-Path $fd 'logs'
    New-Item -ItemType Directory -Force -Path $logs | Out-Null

    New-DevelPack $fl (Join-Path $fd 'devel')
    New-DevelPack $fl (Join-Path $fd 'devel-noig')
    [IO.Compression.ZipFile]::ExtractToDirectory($archives["php-$fl"], (Join-Path $fd 'php'))
    [IO.Compression.ZipFile]::ExtractToDirectory($archives['zstd'], (Join-Path $fd 'deps'))
    Copy-Item -Recurse -LiteralPath $sources['igbinary'] -Destination (Join-Path $fd 'igbinary')
    Copy-Item -Recurse -LiteralPath $sources['redis'] -Destination (Join-Path $fd 'redis')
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
    # The variant without igbinary gets its own copy of the patched PhpRedis source,
    # in a folder with no igbinary next to it.
    $noigRoot = Join-Path $fd 'noig'
    New-Item -ItemType Directory -Force -Path $noigRoot | Out-Null
    Copy-Item -Recurse -LiteralPath (Join-Path $fd 'redis') -Destination (Join-Path $noigRoot 'redis')

    Write-Host '  igbinary ...'
    $phpize = Join-Path $fd 'devel\phpize.bat'
    $deps = Join-Path $fd 'deps'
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

    Write-Host '  PhpRedis with igbinary ...'
    $withIg = Build-PhpRedis (Join-Path $fd 'redis') (Join-Path $fd 'devel') $true (Join-Path $logs 'redis.log') $fl $fd
    Write-Host '  PhpRedis without igbinary ...'
    $noIg = Build-PhpRedis (Join-Path $noigRoot 'redis') (Join-Path $fd 'devel-noig') $false (Join-Path $logs 'redis-noig.log') $fl $fd

    $phpExe = Join-Path $fd 'php\php.exe'
    $ext = Join-Path $fd 'php\ext'
    $selfcheck = Join-Path $PSScriptRoot 'selfcheck.php'
    Step "Self-check of the $($fl.ToUpper()) DLLs with igbinary in the official PHP $php"
    $check = & $phpExe -n -d "extension_dir=$ext" -d "extension=$($igDll.FullName)" -d "extension=$($withIg.Dll)" $selfcheck $fl $redisVersion $igbinaryVersion
    $check | ForEach-Object { Write-Host "  $_" }
    if ($LASTEXITCODE -ne 0) { throw "Self-check failed for $fl with igbinary" }
    Step "Self-check of the $($fl.ToUpper()) DLL without igbinary in the official PHP $php"
    $check = & $phpExe -n -d "extension_dir=$ext" -d "extension=$($noIg.Dll)" $selfcheck $fl $redisVersion '-'
    $check | ForEach-Object { Write-Host "  $_" }
    if ($LASTEXITCODE -ne 0) { throw "Self-check failed for $fl without igbinary" }

    # Package
    $zip = New-Package "php_redis-$redisVersion-igbinary-$igbinaryVersion-$phpLine-$fl-$phpCompiler-x64" @($withIg.Dll, $igDll.FullName) $true $withIg.Configure $withIg.Imports $fl $fd
    $results += [pscustomobject]@{ Flavour = "$fl with igbinary"; Zip = $zip }
    $zip = New-Package "php_redis-$redisVersion-$phpLine-$fl-$phpCompiler-x64" @($noIg.Dll) $false $noIg.Configure $noIg.Imports $fl $fd
    $results += [pscustomobject]@{ Flavour = "$fl without igbinary"; Zip = $zip }
}

# ---------------------------------------------------------------- checksums
$sums = foreach ($f in Get-ChildItem -LiteralPath $dist -Recurse -File -Include '*.dll', '*.zip' | Sort-Object FullName) {
    "$(Get-Sha256 $f.FullName)  $($f.FullName.Substring($dist.Length + 1).Replace('\', '/'))"
}
Set-Content -LiteralPath (Join-Path $dist 'SHA256SUMS') -Value $sums -Encoding ASCII

Step 'Done'
foreach ($r in $results) { Write-Host "$($r.Flavour): $($r.Zip)" }
Write-Host "Checksums: $(Join-Path $dist 'SHA256SUMS')"
Write-Host ("Time: {0:mm\:ss}" -f ((Get-Date) - $started))
