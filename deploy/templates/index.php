<?php

declare(strict_types=1);

/**
 * Front controller di PRODUZIONE (https://ecf.edysma.com).
 *
 * Sta nella root del dominio, accanto all'admin (index.html, assets/)
 * e a embed.js. Il codice del backend (src, vendor, .env) vive nella
 * cartella ./app, protetta da accesso diretto (vedi app/.htaccess).
 *
 * Se in futuro l'app venisse spostata in una sottocartella, il base path
 * si configura via APP_BASE_PATH dentro app/.env.
 */

require __DIR__ . '/app/vendor/autoload.php';

/** @var \Slim\App $app */
$app = require __DIR__ . '/app/src/bootstrap.php';

$app->run();
