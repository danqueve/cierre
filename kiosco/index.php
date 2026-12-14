<?php

declare(strict_types=1);

// Pantalla de la tablet de fichaje. Es PHP solo para versionar el CSS y el JavaScript por la fecha del archivo
// (asset()), así una tablet nunca se queda con un app.js viejo. No usa sesión ni base de datos.
require_once __DIR__ . '/../includes/assets.php';

header('Cache-Control: no-cache');
$ruta = static function (string $archivo): string {
    return '../' . asset('kiosco/' . $archivo);
};
?>
<!doctype html>
<html lang="es-AR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<meta name="theme-color" content="#101418">
<meta name="robots" content="noindex">
<title>Fichaje · Imperio</title>
<link rel="manifest" href="manifest.json">
<link rel="icon" href="icono.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= $ruta('kiosco.css') ?>">
</head>
<body>

<!-- Pantalla principal -->
<section id="vista-principal" class="kiosco">
  <div class="col-reloj">
    <div class="empresa">Imperio · Fichaje</div>
    <div class="reloj" id="reloj">--:--<span id="seg">:--</span></div>
    <div class="fecha" id="fecha">&nbsp;</div>
    <p class="instruccion">Ingresá tu PIN para fichar<br><small>El primer toque del día es la entrada; los siguientes, la salida</small></p>
    <div class="rechazadas oculto" id="rechazadas" role="alert"></div>
    <div class="estado" id="estado"><span class="punto"></span><span id="estado-txt">Conectando…</span></div>
  </div>

  <div class="col-pin">
    <div class="aviso-dia oculto" id="aviso-dia">Hoy no se ficha</div>
    <div class="puntos" id="puntos"><i></i><i></i><i></i><i></i><i></i></div>
    <div class="msg-pin" id="msg-pin">&nbsp;</div>
    <div class="teclado" id="teclado">
      <button data-k="1">1</button><button data-k="2">2</button><button data-k="3">3</button>
      <button data-k="4">4</button><button data-k="5">5</button><button data-k="6">6</button>
      <button data-k="7">7</button><button data-k="8">8</button><button data-k="9">9</button>
      <button data-k="borrar" class="tecla-sec" aria-label="Borrar">⌫</button>
      <button data-k="0">0</button>
      <button data-k="limpiar" class="tecla-sec" aria-label="Limpiar">✕</button>
    </div>
  </div>
</section>

<!-- Confirmación -->
<section id="vista-ok" class="confirmacion oculto">
  <div class="ok-inicial" id="ok-inicial">?</div>
  <div class="ok-saludo" id="ok-saludo">Buen día</div>
  <div class="ok-nombre" id="ok-nombre">—</div>
  <div class="ok-tipo" id="ok-tipo">ENTRADA</div>
  <div class="ok-hora" id="ok-hora">--:--</div>
  <div class="ok-nota" id="ok-nota"></div>
</section>

<!-- Tablet sin activar -->
<section id="vista-activar" class="activar oculto">
  <h1>Tablet no activada</h1>
  <p>Desde Cierres entrá a <b>Asistencia → Ajustes → Tablets</b>, creá una tablet y abrí en este aparato el enlace de activación que se muestra (se muestra una sola vez).</p>
</section>

<script src="<?= $ruta('sha256.js') ?>"></script>
<script src="<?= $ruta('app.js') ?>"></script>
</body>
</html>
