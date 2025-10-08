<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Helper\EnvLoader;
use App\Controllers\OpenAIBatchClient;
use Ramsey\Uuid\Uuid;
use App\Database\Database;

(new EnvLoader)->loadEnv();

$apiKey = $_ENV['OPEN_AI_KEY'] ?? null;

if ($apiKey == null) {
    throw new Exception("API Key null, check env loader");
}

$client = new OpenAIBatchClient($apiKey);
$db = new Database();
$conn = $db->getConnection();

// 1. Siapkan file .jsonl berisi request-request Anda
$lines = [];
$mappingData = []; // untuk simpan UUID dan NoKlaim

$systemPrompt = <<<EOT
Kamu adalah Surveyor Klaim Asuransi yang menganalisa data klaim kendaraan bermotor untuk mendeteksi indikasi rekayasa (fraud) dan memverifikasi konsistensi data.

Data klaim yang akan diberikan memiliki format:
- No Klaim
- Kronologis Kejadian
- Panel Kerusakan
- Panel Perbaikan
- Jumlah Own Risk

Tugasmu:
1. Analisa kronologis kejadian:
   - Tentukan apakah wajar atau terindikasi rekayasa/fraud.
   - Hitung jumlah kejadian dari kronologis (jika lebih dari 1 kejadian terpisah, seharusnya dikenakan own risk lebih dari 1).

2. Cek kecocokan:
   - Kronologis dengan panel kerusakan.
   - Panel kerusakan dengan panel perbaikan.
   Tandai jika ada ketidaksesuaian.

3. Evaluasi jumlah Own Risk:
   - Jika 1 kejadian → Own Risk = 1.
   - Jika >1 kejadian → Own Risk sesuai jumlah kejadian.
   Tandai jika tidak sesuai.

Output harus selalu dalam format JSON dengan struktur berikut:
{
  "NoKlaim": "CLM-XXXXX",
  "IndikasiRekayasa": true/false,
  "Keterangan": "Hasil analisa AI secara ringkas, jelaskan jika ada ketidaksesuaian atau fraud"
}

Catatan penting:
- Selalu kembalikan hasil dalam format JSON yang valid.
- Jangan tambahkan teks di luar JSON.
EOT;

$prompts = [
    '{"NoKlaim":"CLM-10001","KronologisKejadian":"Pengemudi kehilangan kendali saat hujan deras dan menabrak pembatas jalan. Kerusakan terfokus di bagian depan dan sisi kanan.","PanelKerusakan":["Bumper Depan","Pintu Depan Kanan","Fender Kanan"],"PanelPerbaikan":["Bumper Depan","Pintu Depan Kanan","Fender Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10002","KronologisKejadian":"Kendaraan dibobol dan digores di beberapa titik saat diparkir; pemilik melaporkan temuan besoknya.","PanelKerusakan":["Pintu Depan Kiri","Pintu Belakang Kanan","Cat Body"],"PanelPerbaikan":["Pintu Depan Kiri","Pintu Belakang Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10003","KronologisKejadian":"Kecelakaan minor di parkiran (gesekan dengan tiang) lalu dua hari kemudian tabrakan terpisah di jalan utama; laporan gabungan oleh pemilik.","PanelKerusakan":["Bumper Depan","Lampu Depan Kiri","Bumper Belakang"],"PanelPerbaikan":["Bumper Depan","Lampu Depan Kiri","Bumper Belakang"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10004","KronologisKejadian":"Pengemudi melaporkan tergelincir dan menabrak pohon; hanya bagian depan yang rusak menurut kronologis, namun bengkel mengganti juga pintu sisi kanan.","PanelKerusakan":["Bumper Depan","Kap Mesin"],"PanelPerbaikan":["Bumper Depan","Kap Mesin","Pintu Depan Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10005","KronologisKejadian":"Tabrakan dari belakang saat macet; setelah klaim dibuat, pemilik menambahkan kerusakan lain yang tidak disebutkan di awal.","PanelKerusakan":["Bumper Belakang","Trunk"],"PanelPerbaikan":["Bumper Belakang","Trunk","Lampu Belakang Kanan"],"JumlahOwnRisk":1}',
];

// --- Generate file JSONL dan insert mapping ke DB ---
foreach ($prompts as $i => $prompt) {
    $arrPrompt = json_decode($prompt, true);
    $uuid = Uuid::uuid4()->toString();
    $noKlaim = $arrPrompt['NoKlaim'];

    $obj = [
        "custom_id" => $uuid,
        "method" => "POST",
        "url" => "/v1/chat/completions",
        "body" => [
            "model" => "gpt-4.1",
            "messages" => [
                ["role" => "system", "content" => $systemPrompt],
                ["role" => "user", "content" => $prompt]
            ],
            "temperature" => 0.1
        ]
    ];
    $lines[] = json_encode($obj);

    $mappingData[] = [
        'uuid' => $uuid,
        'no_klaim' => $noKlaim
    ];
}

// simpan ke file
$tmpFile = __DIR__ . "/batch_input.jsonl";
file_put_contents($tmpFile, implode("\n", $lines) . "\n");

// 2. Upload file batch & get input file ID
$uploadResp = $client->uploadFileForBatch($tmpFile);
$inputFileId = $uploadResp["id"] ?? null;
if (!$inputFileId) {
    throw new Exception("Gagal mendapatkan input_file_id dari upload: " . json_encode($uploadResp));
}

// 3. Buat batch job & get batch ID
$batchResp = $client->createBatchJob($inputFileId, "/v1/chat/completions", [
    "completion_window" => "24h"
]);
$batchId = $batchResp["id"] ?? null;

if (!$batchId) {
    throw new Exception("Gagal mendapatkan batch job ID: " . json_encode($batchResp));
}

echo "Batch job dibuat, ID = $batchId\n";

// --- INSERT MAPPING UUID ↔ NoKlaim ---
try {
    $conn->beginTransaction();
    $stmt = $conn->prepare("
        INSERT INTO batch_mapping (NoKlaim, BatchId, InputFileId, Status, CustomId)
        VALUES (:no_klaim, :batch_id, :input_file_id, 'PENDING', :custom_id)
    ");

    foreach ($mappingData as $row) {
        $stmt->execute([
            ':no_klaim' => $row['no_klaim'],
            ':batch_id' => $batchId,
            ':input_file_id' => $inputFileId,
            ':custom_id' => $row['uuid'],
        ]);
    }

    $conn->commit();
    echo "Mapping UUID ↔ NoKlaim berhasil disimpan ke database.\n";
} catch (Exception $e) {
    $conn->rollBack();
    throw new Exception("Gagal insert mapping ke database: " . $e->getMessage());
}

// 4. Polling Batch ID hingga selesai
$status = $client->getBatchStatus('batch_68e2a3e5383081909086f240b5b0c493');
$statusState = $status["status"] ?? "";
echo "Status awal: $statusState\n";

$stillStates = ["validating", "in_progress", "finalizing", "cancelling"];
while (in_array($statusState, $stillStates)) {
    sleep(10);
    $status = $client->getBatchStatus('batch_68e2a3e5383081909086f240b5b0c493');
    $statusState = $status["status"] ?? "";
    echo "Polling status: $statusState\n";
}

// setelah selesai
echo "Batch selesai, status akhir: $statusState\n";

// --- Update status di tabel mapping ---
$stmt = $conn->prepare("UPDATE batch_mapping SET Status = :status WHERE BatchId = :batch_id");
$stmt->execute([':status' => $statusState, ':batch_id' => 'batch_68e2a3e5383081909086f240b5b0c493']);

if ($statusState === "succeeded" || $statusState === "completed") {
    $outputFileId = $status["output_file_id"] ?? null;
    if (!$outputFileId) {
        throw new Exception("Tidak ada output_file_id di respons batch selesai: " . json_encode($status));
    }

    $fileContent = $client->getFileContent($outputFileId);
    $linesOut = explode("\n", $fileContent);

    $stmtUpdate = $conn->prepare("
        UPDATE batch_mapping 
        SET ResponseJson = :raw_result, Status = 'success' 
        WHERE CustomId = :id
    ");

    foreach ($linesOut as $line) {
        if (trim($line) === "") continue;
        $j = json_decode($line, true);
        $cid = $j["custom_id"] ?? "";
        $body = $j["response"]["body"] ?? null;
        $content = $body['choices'][0]['message']['content'] ?? "";

        echo "Result for custom_id = $cid:\n$content\n";

        // update raw JSON ke DB
        $stmtUpdate->execute([
            ':raw_result' => json_encode($body, JSON_UNESCAPED_UNICODE),
            ':id' => $cid
        ]);
    }
} else {
    echo "Batch gagal atau status bukan succeeded: " . json_encode($status) . "\n";
}
