<?php
$serverName = "100.116.7.74\SQLEXPRESS";
$database   = "LHOPITAL";
$username   = "Adminhospital";
$password   = "caradebola";

try {
    $dsn = "odbc:Driver={ODBC Driver 17 for SQL Server};Server=$serverName;Database=$database;TrustServerCertificate=yes;";
    $conn = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    try {
        $dsnFallback = "odbc:Driver={SQL Server};Server=$serverName;Database=$database;";
        $conn = new PDO($dsnFallback, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
    } catch (PDOException $e2) {
        die("Error de conexión a SQL Server: " . $e2->getMessage());
    }
}
?>