@echo off
rem Serves www\index.php (phpinfo) with our PHP 8.5 NTS and php.ini, on this PC only.
rem Stop with Ctrl+C. Stop it before rebuilding PhpRedis: a running PHP locks the DLLs.
set "PHPDIR=%~dp0php-8.5.14-nts-Win32-vs17-x64"
echo Open http://127.0.0.1:8085/ in your browser.
"%PHPDIR%\php.exe" -c "%PHPDIR%\php.ini" -S 127.0.0.1:8085 -t "%~dp0www"
pause
