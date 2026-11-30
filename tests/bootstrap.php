<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

// keep progress output from interleaving with PHPUnit's
hexydec\ipaddresses\generate::$silent = true;
