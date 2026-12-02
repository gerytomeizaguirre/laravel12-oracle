"""Predicción de la próxima falla de un activo a partir de su historial de mantenimientos correctivos.

Entrada (stdin, JSON): {"fechas": ["YYYY-MM-DD", ...]}  fechas de los correctivos del activo.
Salida (stdout, JSON):
  {"estado": "suficiente", "modelo": "regresion_lineal" | "intervalo_promedio", "proxima_fecha": "YYYY-MM-DD",
   "intervalo_estimado_dias": float, "r2": float | null, "observaciones": int, "detalle": str}
  {"estado": "insuficiente", "observaciones": int, "detalle": str}
  {"estado": "no_aplicable", "observaciones": int, "detalle": str}

Sin sensores ni datos externos: solo el historial recibido. No inventa precisión: r2 es el ajuste dentro de la muestra
(no una tasa de acierto) y se informa tal cual. Solo usa la biblioteca estándar.
"""

import json
import sys
from datetime import date, timedelta
from statistics import mean, pstdev

MINIMO_INTERVALOS = 3


def responder(datos):
    # ASCII escapado: independiente de la codificación de la consola (cp1252 en Windows).
    sys.stdout.write(json.dumps(datos, ensure_ascii=True))


def regresion(xs, ys):
    """Mínimos cuadrados ordinarios: y = a + b x. Devuelve (a, b, r2)."""
    mx, my = mean(xs), mean(ys)
    sxx = sum((x - mx) ** 2 for x in xs)
    if sxx == 0:
        return my, 0.0, None
    b = sum((x - mx) * (y - my) for x, y in zip(xs, ys)) / sxx
    a = my - b * mx
    sst = sum((y - my) ** 2 for y in ys)
    sse = sum((y - (a + b * x)) ** 2 for x, y in zip(xs, ys))
    r2 = None if sst == 0 else 1 - sse / sst
    return a, b, r2


def main():
    try:
        entrada = json.loads(sys.stdin.read() or "{}")
        fechas = sorted({date.fromisoformat(f) for f in entrada.get("fechas", [])})
    except (ValueError, TypeError, AttributeError):
        responder({"estado": "no_aplicable", "observaciones": 0, "detalle": "Datos de entrada no válidos."})
        return

    intervalos = [(fechas[i + 1] - fechas[i]).days for i in range(len(fechas) - 1)]
    intervalos = [d for d in intervalos if d > 0]
    n = len(intervalos)
    if n < MINIMO_INTERVALOS:
        responder({"estado": "insuficiente", "observaciones": len(fechas),
                   "detalle": f"Se necesitan al menos {MINIMO_INTERVALOS + 1} correctivos en fechas distintas; hay {len(fechas)}."})
        return

    xs = list(range(n))
    a, b, r2 = regresion(xs, intervalos)
    promedio = mean(intervalos)
    variacion = pstdev(intervalos) / promedio if promedio > 0 else None
    ultimo = fechas[-1]

    if r2 is not None and r2 >= 0.5:
        estimado = a + b * n
        if estimado <= 0:
            responder({"estado": "no_aplicable", "observaciones": len(fechas),
                       "detalle": "La tendencia lineal proyecta un intervalo no positivo: el modelo no es aplicable."})
            return
        modelo = "regresion_lineal"
        detalle = f"Tendencia lineal de los intervalos entre fallas (pendiente {b:+.1f} días por falla)."
    elif variacion is not None and variacion <= 0.35:
        estimado = promedio
        modelo = "intervalo_promedio"
        detalle = "Sin tendencia lineal clara, pero los intervalos son estables: se usa el intervalo promedio."
    else:
        responder({"estado": "no_aplicable", "observaciones": len(fechas),
                   "detalle": "Los intervalos entre fallas son irregulares: no hay un patrón que permita estimar."})
        return

    responder({"estado": "suficiente", "modelo": modelo, "observaciones": len(fechas),
               "intervalo_estimado_dias": round(estimado, 1), "r2": None if r2 is None else round(r2, 3),
               "proxima_fecha": (ultimo + timedelta(days=round(estimado))).isoformat(), "detalle": detalle})


if __name__ == "__main__":
    main()
