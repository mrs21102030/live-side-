@echo off
REM AutoWebix - local preview (double-click this file)
REM Opens the site on http://localhost:8321 - all links (Blog, Services...) will work.
REM If Python is not installed, this will show an error - in that case upload the files to hosting instead.
python server.py
if errorlevel 1 py server.py
if errorlevel 1 (
  echo.
  echo Python is not installed on this computer.
  echo Please upload the files to your hosting instead, or install Python from python.org
  pause
  exit /b 1
)
pause
