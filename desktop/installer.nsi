; Installs billing for the current Windows user, so no administrator is needed.
; Bills live in the user's BillingData folder, which this never touches.
Unicode true
!include "MUI2.nsh"

Name "Billing"
OutFile "${OUTPUT}"
InstallDir "$LOCALAPPDATA\Programs\Billing"
RequestExecutionLevel user
SetCompressor /SOLID lzma
VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "Billing"
VIAddVersionKey "FileDescription" "Billing setup"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" ""

!define MUI_ICON "${SOURCE}/billing.ico"
!define MUI_UNICON "${SOURCE}/billing.ico"
!define MUI_WELCOMEPAGE_TEXT "This installs Billing on this computer and puts an icon on your desktop.$\r$\n$\r$\nIf you already use Billing, close it first. Your bills are kept."
!define MUI_FINISHPAGE_RUN
!define MUI_FINISHPAGE_RUN_TEXT "Open Billing now"
!define MUI_FINISHPAGE_RUN_FUNCTION OpenBilling
!define MUI_UNCONFIRMPAGE_TEXT_TOP "This removes the program. Your bills stay in the BillingData folder in your user folder."
!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

!define KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\Billing"

; Windows locks a program while it runs, so opening it for writing tells us.
!macro STOP_IF_RUNNING
  ${If} ${FileExists} "$INSTDIR\python\pythonw.exe"
  retry:
    ClearErrors
    FileOpen $0 "$INSTDIR\python\pythonw.exe" a
    ${If} ${Errors}
      MessageBox MB_YESNO "Billing is still running. Save your work, then press Yes to close it and continue." /SD IDNO IDYES stop
      SetErrorLevel 2
      Quit
  stop:
      nsExec::Exec `powershell -NoProfile -Command "Get-Process pythonw -ErrorAction SilentlyContinue | Where-Object { $$_.Path -eq (Join-Path $$env:LOCALAPPDATA 'Programs\Billing\python\pythonw.exe') } | Stop-Process -Force"`
      Pop $0
      Sleep 1500
      Goto retry
    ${EndIf}
    FileClose $0
  ${EndIf}
!macroend

Function OpenBilling
  ExecShell "" "$DESKTOP\Billing.lnk"
FunctionEnd

Section
  !insertmacro STOP_IF_RUNNING
  RMDir /r "$INSTDIR\python"
  RMDir /r "$INSTDIR\app"
  SetOutPath "$INSTDIR\python"
  File /r "${SOURCE}/python/*.*"
  SetOutPath "$INSTDIR\app"
  File /r "${SOURCE}/app/*.*"
  SetOutPath "$INSTDIR"
  File "${SOURCE}/billing.ico"
  WriteUninstaller "$INSTDIR\Uninstall.exe"

  SetOutPath "$INSTDIR\app"
  CreateShortcut "$DESKTOP\Billing.lnk" "$INSTDIR\python\pythonw.exe" '"$INSTDIR\app\desktop.py"' "$INSTDIR\billing.ico"
  CreateShortcut "$SMPROGRAMS\Billing.lnk" "$INSTDIR\python\pythonw.exe" '"$INSTDIR\app\desktop.py"' "$INSTDIR\billing.ico"

  WriteRegStr HKCU "${KEY}" "DisplayName" "Billing"
  WriteRegStr HKCU "${KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKCU "${KEY}" "DisplayIcon" "$INSTDIR\billing.ico"
  WriteRegStr HKCU "${KEY}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKCU "${KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
  WriteRegStr HKCU "${KEY}" "QuietUninstallString" '"$INSTDIR\Uninstall.exe" /S'
  WriteRegDWORD HKCU "${KEY}" "NoModify" 1
  WriteRegDWORD HKCU "${KEY}" "NoRepair" 1
SectionEnd

Section "Uninstall"
  !insertmacro STOP_IF_RUNNING
  SetOutPath "$TEMP"
  RMDir /r "$INSTDIR\python"
  RMDir /r "$INSTDIR\app"
  RMDir /r "$LOCALAPPDATA\Billing\window"
  RMDir "$LOCALAPPDATA\Billing"
  Delete "$DESKTOP\Billing.lnk"
  Delete "$SMPROGRAMS\Billing.lnk"
  Delete "$INSTDIR\billing.ico"
  Delete "$INSTDIR\Uninstall.exe"
  RMDir "$INSTDIR"
  DeleteRegKey HKCU "${KEY}"
SectionEnd
