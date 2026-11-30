<?php
require __DIR__ . '/includes/db.php';

// Salir solo funciona por POST con token CSRF: así un enlace o una imagen ajena no puede cerrarte la sesión.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['user_id'])) {
    header('Location: ' . (empty($_SESSION['user_id']) ? 'index.php' : pagina_inicio()));
    exit;
}
csrf_verify();

sesion_cerrar();
header('Location: index.php');
exit;
