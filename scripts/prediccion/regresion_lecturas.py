"""Riesgo predictivo de un medidor: regresión lineal de sus lecturas frente a su umbral.

Entrada (stdin, JSON):
  {"puntos": [[dia, valor], ...], "hoy": dia, "umbral_maximo": float | null, "umbral_minimo": float | null,
   "horizonte_dias": int}
  `dia` es el número de días desde una fecha de referencia (puede tener decimales).
Salida (stdout, JSON):
  {"estado": "riesgo", "umbral": "maximo" | "minimo", "valor_umbral": float, "dia_estimado": float,
   "dias_hasta": float, "pendiente": float, "intercepto": float, "r2": float, "error_estandar": float,
   "error_dias": float | null, "confianza": "alta" | "media" | "baja", "observaciones": int, "detalle": str}
  {"estado": "sin_riesgo" | "insuficiente" | "no_aplicable", "observaciones": int, "detalle": str, ...}

Mínimos cuadrados ordinarios con la biblioteca estándar. r2 es el ajuste dentro de la muestra y el error estándar el
de los residuos; el error en días es el error estándar dividido entre la pendiente. Nunca crea mantenimientos: solo
estima; el Supervisor decide.
"""

import json
import math
import sys
from statistics import mean

MINIMO_PUNTOS = 3


def responder(datos):
    sys.stdout.write(json.dumps(datos, ensure_ascii=True))


def regresion(xs, ys):
    mx, my = mean(xs), mean(ys)
    sxx = sum((x - mx) ** 2 for x in xs)
    if sxx == 0:
        return None
    b = sum((x - mx) * (y - my) for x, y in zip(xs, ys)) / sxx
    a = my - b * mx
    residuos = [y - (a + b * x) for x, y in zip(xs, ys)]
    sse = sum(r ** 2 for r in residuos)
    sst = sum((y - my) ** 2 for y in ys)
    r2 = 1.0 if sst == 0 else max(0.0, 1 - sse / sst)
    gl = len(xs) - 2
    se = math.sqrt(sse / gl) if gl > 0 else 0.0
    return a, b, r2, se


def confianza(r2, n):
    if r2 >= 0.8 and n >= 5:
        return "alta"
    if r2 >= 0.5:
        return "media"
    return "baja"


def main():
    try:
        datos = json.loads(sys.stdin.read() or "{}")
        puntos = [(float(p[0]), float(p[1])) for p in datos.get("puntos", [])]
        hoy = float(datos.get("hoy", 0))
        maximo = datos.get("umbral_maximo")
        minimo = datos.get("umbral_minimo")
        horizonte = float(datos.get("horizonte_dias", 180))
    except (ValueError, TypeError, IndexError):
        responder({"estado": "no_aplicable", "observaciones": 0, "detalle": "Entrada no valida."})
        return
    n = len(puntos)
    if maximo is None and minimo is None:
        responder({"estado": "no_aplicable", "observaciones": n, "detalle": "El medidor no tiene umbral."})
        return
    if n < MINIMO_PUNTOS:
        responder({"estado": "insuficiente", "observaciones": n, "detalle": "Se necesitan al menos 3 lecturas."})
        return
    ajuste = regresion([p[0] for p in puntos], [p[1] for p in puntos])
    if ajuste is None:
        responder({"estado": "insuficiente", "observaciones": n, "detalle": "Las lecturas no abarcan dias distintos."})
        return
    a, b, r2, se = ajuste
    base = {"pendiente": b, "intercepto": a, "r2": round(r2, 4), "error_estandar": round(se, 4), "observaciones": n}
    candidatos = []
    if maximo is not None and b > 0:
        candidatos.append(("maximo", float(maximo)))
    if minimo is not None and b < 0:
        candidatos.append(("minimo", float(minimo)))
    for nombre, umbral in candidatos:
        dia = (umbral - a) / b
        dias_hasta = max(0.0, dia - hoy)
        if dias_hasta <= horizonte:
            responder(dict(base, estado="riesgo", umbral=nombre, valor_umbral=umbral, dia_estimado=round(max(dia, hoy), 4),
                           dias_hasta=round(dias_hasta, 4), error_dias=round(se / abs(b), 4) if b != 0 else None,
                           confianza=confianza(r2, n),
                           detalle="La tendencia alcanza el umbral " + nombre + " dentro del horizonte."))
            return
    responder(dict(base, estado="sin_riesgo", detalle="La tendencia no alcanza el umbral dentro del horizonte."))


if __name__ == "__main__":
    main()
