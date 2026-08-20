@echo off
:: ضبط ترميز النافذة إلى UTF-8 لمنع تشوه النصوص والرموز
chcp 65001 > nul

:: تشغيل سكريبت PowerShell مع فرض ترميز UTF-8 للإشارات والمخرجات
powershell -NoProfile -ExecutionPolicy Bypass -Command "$OutputEncoding = [Console]::OutputEncoding = [System.Text.Encoding]::UTF8; & '%~dp0installer\bootstrap.ps1'"

pause