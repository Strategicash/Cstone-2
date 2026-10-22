<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';

session_unset();
session_destroy();
header('Location: login.php');
exit;
?>
