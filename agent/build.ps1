# Compile l'agent d'impression « Caisse UV Print » avec le compilateur C# fourni avec Windows
# (.NET Framework 4, rien à installer). Le fichier produit est proposé au téléchargement
# dans Paramètres → Ticket de caisse.
#
#   powershell -ExecutionPolicy Bypass -File agent\build.ps1

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path $csc)) { $csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework\v4.0.30319\csc.exe' }
if (-not (Test-Path $csc)) { throw "Compilateur C# (.NET Framework 4) introuvable" }

$outDir = Join-Path $root 'public\telechargements'
New-Item -ItemType Directory -Force $outDir | Out-Null
$out = Join-Path $outDir 'CaisseUVPrint.exe'

& $csc /nologo /target:winexe /optimize+ /codepage:65001 /platform:anycpu `
    "/out:$out" `
    /r:System.dll /r:System.Drawing.dll /r:System.Windows.Forms.dll /r:System.Web.Extensions.dll `
    (Join-Path $PSScriptRoot 'CaisseUVPrint.cs')
if ($LASTEXITCODE -ne 0) { throw "Echec de la compilation" }
Write-Host "Agent compile : $out"
