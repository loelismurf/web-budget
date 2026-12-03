# Rechnet die von tests/export_excel.php erzeugten XLSX-Dateien in Excel nach
# und vergleicht jede Formelzelle mit dem Wert, den die App berechnet hat.
#   powershell -File tests/export_excel_pruefen.ps1 <ausgabeordner>
param([string]$Ordner = (Join-Path $PSScriptRoot 'ausgabe'))

$Ordner = (Resolve-Path $Ordner).Path
$soll = Get-Content (Join-Path $Ordner 'soll.json') -Raw -Encoding UTF8 | ConvertFrom-Json
$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$fehler = 0
$geprueft = 0
try {
    foreach ($datei in $soll.PSObject.Properties) {
        $wb = $excel.Workbooks.Open((Join-Path $Ordner $datei.Name), 0, $true)
        $excel.CalculateFull()
        foreach ($blatt in $datei.Value.PSObject.Properties) {
            $ws = $wb.Worksheets.Item($blatt.Name)
            foreach ($zelle in $blatt.Value.PSObject.Properties) {
                $c = $ws.Range($zelle.Name)
                $geprueft++
                $ist = $c.Value2
                if ($ist -isnot [double] -or [math]::Abs($ist - [double]$zelle.Value.v) -gt 0.005) {
                    $fehler++
                    Write-Output ("FEHLER {0} {1}!{2}: Excel={3} App={4}  ={5}" -f $datei.Name, $blatt.Name, $zelle.Name, $c.Text, $zelle.Value.v, $zelle.Value.f)
                }
            }
        }
        $wb.Close($false)
    }
} finally {
    $excel.Quit()
    [void][Runtime.InteropServices.Marshal]::ReleaseComObject($excel)
}
Write-Output "$geprueft Formelzellen geprueft, $fehler Abweichungen"
if ($fehler -gt 0) { exit 1 }
