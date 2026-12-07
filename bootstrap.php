<?php

require_once __DIR__ . '/lib/Env.php';
require_once __DIR__ . '/lib/Utils.php';
require_once __DIR__ . '/lib/Storage.php';
require_once __DIR__ . '/lib/Ai.php';
require_once __DIR__ . '/lib/Render.php';

Env::load(__DIR__ . '/.env');
$storage = new Storage(__DIR__);
$storage->ensureDirs();
