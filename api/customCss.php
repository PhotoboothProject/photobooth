<?php

/** @var array $config */

require_once __DIR__ . '/../lib/boot.php';

header('Content-Type: text/css; charset=UTF-8');
header('Cache-Control: no-store');

echo $config['ui']['custom_css'];
