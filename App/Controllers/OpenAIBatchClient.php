<?php

namespace App\Controllers;

class OpenAIBatchClient
{
    private $apiKey;
    private $baseUrl = "https://api.openai.com/v1";

    public function __construct($apiKey)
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
            throw new \Exception("cURL error: $err");
        }
        $data = json_decode($resp, true);
        if ($data === null) {
            throw new \Exception("JSON decode error atau respons tidak valid: $resp");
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
        $cfile = new \CURLFile($pathToJsonlFile);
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
            throw new \Exception("cURL error getFileContent: $err");
        }
        return $resp;
    }
}
