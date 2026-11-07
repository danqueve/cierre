# Diseño: Skyline Déco

El sistema visual de Imperio Cierres sale del rascacielos art déco del logo. Las hojas de estilo son dos:

- `assets/css/skyline.css`: tokens (colores, tipografías, patrones) y componentes base (`.btn`, `.input`, `.field`, `.seg`, `.tag`, `.table`, `.dialog`).
- `assets/css/imperio.css`: las pantallas (header, carga de cobranzas, jornales, dashboard, historial, hojas A4, login y usuarios).

Cada página carga las dos, en ese orden.

## Colores

| Token | Valor | Uso |
|---|---|---|
| `--sk-marino` | `#13203A` | Header, paneles oscuros (resumen, directorio, detalle) y texto principal |
| `--sk-acero` | `#2F6DB3` | Botón principal, links, torres y barras |
| `--sk-cromo` | `#9AA8BA` | Bordes de campos y marcos de paneles |
| `--sk-niebla` | `#E8EDF3` | Fondo de página |
| `--sk-oro` | `#E0A526` | Solo lo más importante: pestaña activa, mejor día y botón de guardar en paneles oscuros |
| `--sk-rojo` | `#9B2C34` | Gastos, descuentos y eliminar |

El dorado se usa poco a propósito, para que no pierda fuerza.

## Tipografía

- **Big Shoulders Display** para títulos y montos.
- **Red Hat Text** para el resto del texto, en 15px de base. Los campos usan 16px para evitar el zoom de iOS.
- Los números van siempre con `font-variant-numeric: tabular-nums`.

## Reglas

- Esquinas rectas en todo (sin `border-radius`).
- Los paneles oscuros llevan un marco cromo interior (`outline` de 1px con `outline-offset: -7px`).
- Las tarjetas de dato llevan una barra inferior de 4px con el color de su significado: acero, cromo, rojo u oro.
- Los gráficos de días son torres (`.imp-bar` en el dashboard y `.imp-cal-tower` en el historial): el patrón de ventanas está en `--sk-ventanas`. El mejor día usa `--sk-ventanas-oro` y lleva una aguja.
- El foco con teclado es un contorno dorado de 2px.
