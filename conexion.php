<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

$serverName = "JACQUIPC\SQLEXPRESS";
$database   = "LHOPITAL";

try {
    $dsn = "sqlsrv:Server=$serverName;Database=$database;TrustServerCertificate=yes;";
    $conn = new PDO($dsn, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("Error de conexión a SQL Server: " . $e->getMessage());
}
?>