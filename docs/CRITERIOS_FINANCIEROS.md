# Criterios financieros

- Una sola fórmula vive en `includes/calculos.php`.
- Invariante: **a cobrar + neto a rendir = bruto - gastos**.
- Todos los importes se redondean a centavos por cierre. Los totales suman valores redondeados.
- Las cobranzas usan el lunes de su semana. En modo diario, la fecha de cobro define lunes y día.
- El reporte mensual publica dos criterios: lunes de la semana y fecha real de cobro.
- Para el criterio por fecha de cobro, saldo y descuento se atribuyen al sábado de la semana.
- Los pagos realizados no se reescriben: las correcciones posteriores quedan como ajustes en la semana actual.
- La trazabilidad exige usuario, fecha, antes, después y motivo.
