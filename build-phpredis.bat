@echo off
rem Builds php_redis.dll and php_igbinary.dll (NTS and TS) with
rem scripts\build-phpredis.ps1. Installs nothing; downloads, build trees and
rem results stay in the folder that holds this checkout (the workspace).
rem Options are passed on, for example:  build-phpredis.bat -Flavour nts
setlocal
title PhpRedis build
cd /d "%~dp0"
echo Building PhpRedis + igbinary. The first run downloads about 100 MB and
echo takes about 10 minutes; later runs take a few minutes.
echo.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\build-phpredis.ps1" %*
set result=%errorlevel%
echo.
if "%result%"=="0" (
    title PhpRedis build - OK
    echo === BUILD OK. The zips are listed above.
) else (
    title PhpRedis build - FAILED
    echo === BUILD FAILED. See the messages above.
)
echo.
pause
exit /b %result%
