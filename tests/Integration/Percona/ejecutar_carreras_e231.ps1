param(
    [ValidateRange(1, 1000)][int] $Desde = 1,
    [ValidateRange(1, 1000)][int] $Hasta = 20
)

$ErrorActionPreference = 'Stop'
if ($Desde -gt $Hasta -or [string]::IsNullOrEmpty($env:E23_DB_PASS)) {
    throw 'Rango o credencial temporal inválidos.'
}

$php = 'C:\php84\php.exe'
$arnes = 'tests/Integration/Percona/CrearReservaConcurrenciaE231.php'
$resumen = @{}

foreach ($modo in @('R1', 'R2', 'R3', 'R4', 'R5')) {
    $resumen[$modo] = [ordered]@{ validas = 0; descartadas = 0; reintentos = 0; recuperadas = 0; rechazos = 0; excepciones = 0; pausadas = 0 }
    for ($numero = $Desde; $numero -le $Hasta; $numero++) {
        $salida = & $php $arnes race $modo $numero
        if ($LASTEXITCODE -ne 0) {
            throw "Fallo del arnés $modo/$numero`: $salida"
        }
        $carrera = $salida | ConvertFrom-Json
        $resultados = @($carrera.resultados)
        $estados = @($resultados | ForEach-Object { $_.estado })
        $nuevas = @($resultados | Where-Object { $_.nueva -eq $true })
        $reintentos = [int](($resultados | Measure-Object -Property bloqueos -Sum).Sum) - $resultados.Count
        $resumen[$modo].reintentos += [Math]::Max(0, $reintentos)
        if ($reintentos -gt 0 -and $estados -notcontains 'excepcion') { $resumen[$modo].recuperadas++ }
        $resumen[$modo].rechazos += @($resultados | Where-Object { $_.estado -eq 'rechazada' }).Count
        $resumen[$modo].excepciones += @($resultados | Where-Object { $_.estado -eq 'excepcion' }).Count
        if ($numero % 2 -eq 0) { $resumen[$modo].pausadas++ }

        $correcta = switch ($modo) {
            'R1' { $nuevas.Count -eq 2 -and $carrera.reservas_recursos -eq 2 -and $carrera.auditoria -eq 2 }
            'R2' { $nuevas.Count -eq 1 -and $estados -contains 'rechazada' -and $carrera.reservas_recursos -eq 1 -and $carrera.auditoria -eq 1 }
            'R3' { $nuevas.Count -eq 2 -and $carrera.reservas_recursos -eq 2 -and $carrera.auditoria -eq 2 }
            'R4' { $nuevas.Count -eq 1 -and $resultados[0].id -eq $resultados[1].id -and $carrera.reservas_recursos -eq 1 -and $carrera.auditoria -eq 1 }
            'R5' { $nuevas.Count -eq 2 -and $resultados[0].id -ne $resultados[1].id -and $carrera.reservas_recursos -eq 2 -and $carrera.auditoria -eq 2 }
        }
        if ($carrera.solapamiento -and $correcta) {
            $resumen[$modo].validas++
        } else {
            $resumen[$modo].descartadas++
            Write-Output "DESCARTADA $modo/$numero`: $salida"
        }
    }
    Write-Output ("{0}: {1}" -f $modo, ($resumen[$modo] | ConvertTo-Json -Compress))
}

if (@($resumen.Values | Where-Object { $_.validas -lt ($Hasta - $Desde + 1) }).Count -gt 0) {
    throw 'Una o más variantes no alcanzaron el número requerido de carreras válidas.'
}
