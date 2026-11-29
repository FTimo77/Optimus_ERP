@echo off
title Optimus ERP - Puente de Auditoria Vehicular
cd /d "%~dp0"

set NODE_BIN=node
if exist "C:\laragon\bin\nodejs\node-v22\node.exe" (
    set NODE_BIN="C:\laragon\bin\nodejs\node-v22\node.exe"
)

echo =====================================================
echo   Optimus ERP - Puente de Auditoria (IP Ecuador)
echo =====================================================
echo.
%NODE_BIN% puente_auditoria.cjs
pause
