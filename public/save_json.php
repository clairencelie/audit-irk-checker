<?php


require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;

$db = new Database();
$conn = $db->getConnection();

$stmt = $conn->query("
    SELECT bm.NoKlaim, bm.ResponseJson
    FROM batch_mapping bm
    WHERE bm.Status = 'success' AND bm.ETLProcessed = 0
");

$insertStmt = $conn->prepare("
    INSERT INTO analisa_klaim (NoKlaim, Keterangan, IndikasiRekayasa, CreatedAt, UpdatedAt)
    VALUES (:no_klaim, :keterangan, :indikasi, NOW(), NOW())
");

$count = 0;
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $json = json_decode($row['ResponseJson'], true);
    if (!$json) continue;

    $hasilAnalisaJson = $json['choices'][0]['message']['content'];
    $hasilAnalisa = json_decode($hasilAnalisaJson, true);

    $insertStmt->execute([
        ':no_klaim' => $row['NoKlaim'],
        ':keterangan' => $hasilAnalisa['Keterangan'] ?? null,
        ':indikasi' => intval($hasilAnalisa['IndikasiRekayasa']) ?? null
    ]);

    $conn->prepare("UPDATE batch_mapping SET ETLProcessed = 1 WHERE NoKlaim = :noklaim")
        ->execute([':noklaim' => $row['NoKlaim']]);

    $count++;
}

echo "ETL selesai. Jumlah data masuk ke analisa_klaim: $count\n";
