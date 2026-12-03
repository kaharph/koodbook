@echo off
rem Starts the Koodbook WebSocket server for live direct messages.
rem Leave this window open while you use messaging; close it to stop the server.
cd /d "%~dp0"
php ws-server.php
pause
