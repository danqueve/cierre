# Criterios financieros

- Una sola fórmula vive en `includes/calculos.php`.
- Invariante: **a cobrar + neto a rendir = bruto - gastos**.
- Todos los importes se redondean a centavos por cierre. Los totales suman valores redondeados.
- Las cobranzas usan el lunes de su semana. En modo diario, la fecha de cobro define lunes y día.
- Los pagos realizados no se reescriben: las correcciones posteriores quedan como ajustes en la semana actual.
- La trazabilidad exige usuario, fecha, antes, después y motivo.

## En qué mes cuenta cada importe (reportes mensuales)

Hay dos criterios. Los dos miden lo mismo; solo cambia el mes al que se asigna cada importe.

| | Por semana | Por fecha de cobro |
|---|---|---|
| Efectivo, transferencias y gastos | el cierre entero, en el mes de su lunes | cada día, en el mes de su fecha |
| Comisión | la de la semana, en el mes del lunes | la parte de cada día, en el mes de ese día |
| Saldo a favor y descuento de créditos | en el mes del lunes | en el mes del sábado (son de la semana) |
| Equivale a | la suma de las fichas del historial | la suma de las celdas del calendario |

- Si la semana empieza y termina en el mismo mes, **los dos criterios dan exactamente lo mismo**. Solo difieren en las semanas compartidas entre dos meses: un lunes de un mes con el sábado en el siguiente.
- La comisión de la semana se reparte entre sus días sin perder ni agregar centavos, así que la suma de los meses da siempre la misma liquidación completa.
- Lo que sale de un mes entra en el otro: sumando todos los meses el total es idéntico con los dos criterios. Lo verifica `tests/Db/ReportesDbTest.php` mes por mes contra consultas SQL independientes sobre los datos reales.
- El historial y el reporte mensual muestran los dos totales juntos y explican la diferencia semana por semana (`comparar_criterios_mes()` en `includes/reportes.php`).
- Los jornales se pagan por semana: cada recibo cuenta en el mes de su lunes.

## Indicadores

- **Mejor semana**: la mayor suma de todas las zonas en una misma semana (por lunes), con su fecha.
- **Promedio semanal**: total del mes por semana dividido la cantidad de semanas con cobros.
- **Comisiones y neto a rendir** del dashboard: suma de las liquidaciones de la semana.
- **Rendiciones pendientes**: cierres de la semana sin una conciliación vigente (conciliada y sin cambios en la liquidación).
- **Tendencia de 12 semanas**: efectivo y transferencias de todas las zonas, una columna por semana (por lunes).

## Exportación a CSV

Para Excel en castellano: UTF-8 con BOM, separador `;`, coma decimal, dos decimales y sin separador de miles (Excel lo toma como número). Los textos que empiezan con `=`, `+`, `-` o `@` se neutralizan con un apóstrofo para que no se interpreten como fórmulas. El archivo sale de las mismas funciones que la pantalla (`includes/reportes_bd.php`): los números nunca difieren.

## Cierre de semana (pantalla *Semanas*, solo administrador)

Una semana cerrada no admite cambios; solo un administrador la reabre, con un motivo. Para cerrarla tiene que haber terminado (desde el lunes siguiente) y cumplir esto:

| Control | Regla |
|---|---|
| Rendiciones | Cada cobranza de la semana tiene su rendición **conciliada** y vigente (si la liquidación cambió después, vuelve a pendiente). **Bloquea.** |
| Horarios de jornales | Ningún turno de más de **20 horas** ni con la entrada o la salida incompleta. **Bloquea.** Los turnos de hasta 20 horas son normales en el negocio. |
| Zonas sin actividad | No todas las zonas operan todas las semanas. Las zonas activas sin cobranza **no bloquean**: el administrador tiene que **confirmar que no tuvieron actividad** (una casilla con la lista de zonas) y esa lista queda guardada en la auditoría. |

**Conciliación:** la diferencia tiene que ser exacta ($0). Una diferencia distinta de cero se puede conciliar, solo un administrador, con un motivo de 10 a 255 caracteres. La tolerancia se revisa después de 4 a 6 semanas de rendiciones reales, con las diferencias que quedaron registradas.

**Semanas anteriores a la puesta en marcha:** no tienen rendiciones cargadas y **se dejan abiertas** (decisión del negocio: no se cierran en bloque ni se fija una fecha de corte). El cierre se usa desde las semanas nuevas, que sí llevan su rendición.
