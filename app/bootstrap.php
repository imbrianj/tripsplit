<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

$config = require APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/app/database.php';

return $config;
