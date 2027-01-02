[Setup]
AppId=BIMoblakConnector
AppName=BIMoblak Connector
AppVersion=0.1.0
DefaultDirName={localappdata}\Programs\BIMoblak Connector
DisableDirPage=yes
DisableProgramGroupPage=yes
UsePreviousAppDir=no
PrivilegesRequired=lowest
ArchitecturesAllowed=x64
OutputDir=target\installer
OutputBaseFilename=BIMoblak-Connector-Setup-x64
Compression=lzma2
WizardStyle=modern
RestartApplications=no
UninstallDisplayIcon={app}\bimoblak-connector.exe

[Languages]
Name: "sl"; MessagesFile: "compiler:Languages\Slovenian.isl"

[Files]
Source: "target\release\bimoblak-connector.exe"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{userstartup}\BIMoblak Connector"; Filename: "{app}\bimoblak-connector.exe"; Parameters: """{app}\connector.json"" --background"; WorkingDir: "{app}"

[Run]
Filename: "{app}\bimoblak-connector.exe"; Parameters: """{app}\connector.json"" --background"; Flags: nowait runhidden

[UninstallDelete]
Type: files; Name: "{app}\connector.json"

[Code]
var
  Connection: TInputQueryWizardPage;
  Projects: TInputDirWizardPage;

procedure InitializeWizard;
begin
  Connection := CreateInputQueryPage(wpWelcome, 'Povezava z BIMoblakom',
    'Uporabite podatke iz nastavitev shrambe podjetja.',
    'Preverite naslov portala in prilepite ključ naprave. Dostop bo uporabljal vaš račun Windows.');
  Connection.Add('Naslov portala HTTPS', False);
  Connection.Add('Ključ naprave', True);
  Connection.Values[0] := 'https://';
  Projects := CreateInputDirPage(Connection.ID, 'Mapa s projekti',
    'Katero mapo lahko uporablja BIMoblak?',
    'Izberite obstoječo lokalno mapo ali vpišite omrežno pot UNC, na primer \\SERVER\Projekti. V portalu bo prikazana kot /Projekti. Connector se zažene ob prijavi v Windows.',
    False, '');
  Projects.Add('Lokalna ali omrežna mapa');
end;

function NextButtonClick(CurPageID: Integer): Boolean;
var
  Key, Folder: String;
begin
  Result := True;
  if CurPageID = Connection.ID then begin
    Key := Trim(Connection.Values[1]);
    Result := (Pos('https://', Trim(Connection.Values[0])) = 1) and
      (Length(Key) = 134) and (Copy(Key, 37, 1) = '.') and (Copy(Key, 70, 1) = '.');
    if not Result then
      MsgBox('Preverite naslov HTTPS in ključ naprave iz portala.', mbError, MB_OK);
  end;
  if CurPageID = Projects.ID then begin
    Folder := Trim(Projects.Values[0]);
    Result := DirExists(Folder) and
      (Pos(Lowercase(AddBackslash(ExpandFileName(Folder))), Lowercase(AddBackslash(ExpandConstant('{app}')))) <> 1);
    if not Result then
      MsgBox('Izberite dosegljivo mapo, ki ne vsebuje namestitve Connectorja.', mbError, MB_OK);
  end;
end;

function QuotedJson(Value: String): String;
begin
  StringChangeEx(Value, '\', '\\', True);
  StringChangeEx(Value, '"', '\"', True);
  Result := '"' + Value + '"';
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  Lines: TArrayOfString;
  Code: Integer;
  FileName: String;
begin
  Result := 'Preverite naslov portala, ključ naprave in dostop do projektne mape.';
  ExtractTemporaryFile('bimoblak-connector.exe');
  FileName := ExpandConstant('{tmp}\connector.json');
  SetArrayLength(Lines, 1);
  Lines[0] := '{"server":' + QuotedJson(Trim(Connection.Values[0])) +
    ',"key":' + QuotedJson(Trim(Connection.Values[1])) +
    ',"root":' + QuotedJson(Trim(Projects.Values[0])) + '}';
  if not SaveStringsToUTF8File(FileName, Lines, False) then exit;
  if not Exec(ExpandConstant('{tmp}\bimoblak-connector.exe'), '"' + FileName + '" --check',
    '', SW_HIDE, ewWaitUntilTerminated, Code) then exit;
  if Code = 0 then Result := '';
end;

procedure CurStepChanged(CurStep: TSetupStep);
begin
  if CurStep = ssPostInstall then begin
    if not FileCopy(ExpandConstant('{tmp}\connector.json'), ExpandConstant('{app}\connector.json'), False) then
      RaiseException('Konfiguracije ni bilo mogoče shraniti.');
    DeleteFile(ExpandConstant('{tmp}\connector.json'));
  end;
end;
