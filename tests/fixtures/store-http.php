<?php
// Only serve synthetic requests on the isolated test process's loopback.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    exit;
}
usleep(30000);
echo 'ok';
