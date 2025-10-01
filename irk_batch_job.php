<?php

class OpenAI_BatchClient
{
    private string $apiKey;
    private string $baseUrl = "https://api.openai.com/v1";

    public function __construct(string $apiKey)
    {
        $this->apiKey = $apiKey;
    }

    private function request(
        string $method,
        string $path,
        array $headers = [],
        $body = null
    ): array {
        $url = $this->baseUrl . $path;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $hdr = array_merge([
            "Authorization: Bearer " . $this->apiKey,
        ], $headers);

        curl_setopt($ch, CURLOPT_HTTPHEADER, $hdr);

        if (strtoupper($method) === "POST") {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        } elseif (strtoupper($method) === "GET") {
            // nothing extra
        } else {
            // bisa tambahkan PUT, DELETE jika perlu
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        }

        $resp = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new Exception("cURL error: $err");
        }
        $data = json_decode($resp, true);
        if ($data === null) {
            throw new Exception("JSON decode error atau respons tidak valid: $resp");
        }
        return $data;
    }

    /**
     * Buat file batch (upload .jsonl)
     * @param string $pathToJsonlFile path ke file .jsonl lokal
     * @return array respons upload file (JSON)
     */
    public function uploadFileForBatch(string $pathToJsonlFile): array
    {
        $headers = [
            "Content-Type: multipart/form-data"
        ];
        $cfile = new CURLFile($pathToJsonlFile);
        $postFields = [
            "purpose" => "batch",
            "file" => $cfile
        ];
        return $this->request("POST", "/files", $headers, $postFields);
    }

    /**
     * Buat batch job
     * @param string $inputFileId ID file (upload) yang akan dipakai sebagai input batch
     * @param string $endpoint API sub-path, misalnya "/v1/chat/completions" atau "/v1/completions"
     * @param array $extraParams parameter tambahan (misal completion_window)
     * @return array respons batch job
     */
    public function createBatchJob(string $inputFileId, string $endpoint, array $extraParams = []): array
    {
        $body = [
            "input_file_id" => $inputFileId,
            "endpoint" => $endpoint,
        ];
        // gabungkan dengan extra params
        $body = array_merge($body, $extraParams);
        return $this->request("POST", "/batches", [
            "Content-Type: application/json"
        ], json_encode($body));
    }

    /**
     * Cek status batch job
     * @param string $batchId
     * @return array respons status batch
     */
    public function getBatchStatus(string $batchId): array
    {
        return $this->request("GET", "/batches/{$batchId}", []);
    }

    /**
     * Ambil isi file output (.jsonl) dari file ID
     * @param string $outputFileId
     * @return string isi file (konten .jsonl)
     */
    public function getFileContent(string $outputFileId): string
    {
        $url = $this->baseUrl . "/files/{$outputFileId}/content";
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer " . $this->apiKey,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err) {
            throw new Exception("cURL error getFileContent: $err");
        }
        return $resp;
    }
}

// --- Contoh penggunaan ---

$apiKey = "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";
$client = new OpenAI_BatchClient($apiKey);

// 1. Siapkan file .jsonl berisi request-request Anda
// Contoh: kita buat file temp jsonl
$lines = [];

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


// misalnya kita ingin 3 prompt berbeda menggunakan chat completions
$prompts = [
    '{"NoKlaim":"CLM-10001","KronologisKejadian":"Pengemudi kehilangan kendali saat hujan deras dan menabrak pembatas jalan. Kerusakan terfokus di bagian depan dan sisi kanan.","PanelKerusakan":["Bumper Depan","Pintu Depan Kanan","Fender Kanan"],"PanelPerbaikan":["Bumper Depan","Pintu Depan Kanan","Fender Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10002","KronologisKejadian":"Kendaraan dibobol dan digores di beberapa titik saat diparkir; pemilik melaporkan temuan besoknya.","PanelKerusakan":["Pintu Depan Kiri","Pintu Belakang Kanan","Cat Body"],"PanelPerbaikan":["Pintu Depan Kiri","Pintu Belakang Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10003","KronologisKejadian":"Kecelakaan minor di parkiran (gesekan dengan tiang) lalu dua hari kemudian tabrakan terpisah di jalan utama; laporan gabungan oleh pemilik.","PanelKerusakan":["Bumper Depan","Lampu Depan Kiri","Bumper Belakang"],"PanelPerbaikan":["Bumper Depan","Lampu Depan Kiri","Bumper Belakang"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10004","KronologisKejadian":"Pengemudi melaporkan tergelincir dan menabrak pohon; hanya bagian depan yang rusak menurut kronologis, namun bengkel mengganti juga pintu sisi kanan.","PanelKerusakan":["Bumper Depan","Kap Mesin"],"PanelPerbaikan":["Bumper Depan","Kap Mesin","Pintu Depan Kanan"],"JumlahOwnRisk":1}',
    '{"NoKlaim":"CLM-10005","KronologisKejadian":"Tabrakan dari belakang saat macet; setelah klaim dibuat, pemilik menambahkan kerusakan lain yang tidak disebutkan di awal.","PanelKerusakan":["Bumper Belakang","Trunk"],"PanelPerbaikan":["Bumper Belakang","Trunk","Lampu Belakang Kanan"],"JumlahOwnRisk":1}',
];

foreach ($prompts as $i => $prompt) {
    $arrPrompt = json_decode($prompt, true);
    $obj = [
        // TODO: Custom id pakai UUID
        "custom_id" => $arrPrompt['NoKlaim'],
        "method" => "POST",
        "url" => "/v1/chat/completions",
        "body" => [
            "model" => "gpt-4.1",  // Anda sebut “model 4.1” — sesuaikan dengan nama model yang valid
            "messages" => [
                ["role" => "system", "content" => $systemPrompt],
                ["role" => "user", "content" => $prompt]
            ],
            "temperature" => 0.1
            ]
        ];
        $lines[] = json_encode($obj);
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

// TODO: Insert Mapping UUID <-> NoKlaim

// 4. Polling Batch ID hingga selesai
$status = $client->getBatchStatus($batchId);
$statusState = $status["status"] ?? "";
echo "Status awal: $statusState\n";

// status yang masih berjalan
$stillStates = ["validating", "in_progress", "finalizing", "cancelling"];
while (in_array($statusState, $stillStates)) {
    // tunggu beberapa detik, misalnya 10 detik
    sleep(10);
    $status = $client->getBatchStatus($batchId);
    $statusState = $status["status"] ?? "";
    echo "Polling status: $statusState\n";
}

// setelah selesai
echo "Batch selesai, status akhir: $statusState\n";

// TODO: Update Status di Mapping

if ($statusState === "completed") {
    $outputFileId = $status["output_file_id"] ?? null;
    if (!$outputFileId) {
        throw new Exception("Tidak ada output_file_id di respons batch selesai: " . json_encode($status));
    }
    $fileContent = $client->getFileContent($outputFileId);
    // fileContent adalah string .jsonl — tiap baris adalah JSON dengan hasil
    // Anda bisa parse baris-per-baris
    $linesOut = explode("\n", $fileContent);
    foreach ($linesOut as $line) {
        if (trim($line) === "") continue;
        $j = json_decode($line, true);
        // misalnya:
        $cid = $j["custom_id"] ?? "";
        $body = $j["response"]["body"] ?? null;
        echo "Result for custom_id = $cid:\n";
        print_r($body['choices'][0]['message']['content']);
        // TODO: Save raw JSON di table mapping
        // TODO: Save hasil analisa klaim
        echo "\n";
    }
} else {
    echo "Batch gagal atau status bukan succeeded: " . json_encode($status) . "\n";
}

// TODO: Reporting (Tele Bot + Email)