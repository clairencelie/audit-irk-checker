<?php

namespace App\Database;

class Database
{
    private $host = "mysql";
    private $db_name = "indikasi_rekayasa_kronologis";
    private $username = "root";
    private $password = "root";
    private $conn;

    public function __construct()
    {
        try {
            $this->conn = new \PDO(
                "mysql:host={$this->host};dbname={$this->db_name};charset=utf8mb4",
                $this->username,
                $this->password
            );
            $this->conn->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            die("DB Connection failed: " . $e->getMessage());
        }
    }

    public function getConnection()
    {
        return $this->conn;
    }

    public function insertKlaim($noKlaim, $kronologis, $jumlahOR)
    {
        $sql = "INSERT INTO klaim_kendaraan (NoKlaim, KronologisKejadian, JumlahOR) 
                VALUES (:noKlaim, :kronologis, :jumlahOR)";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':noKlaim' => $noKlaim,
            ':kronologis' => $kronologis,
            ':jumlahOR' => $jumlahOR
        ]);
        return $this->conn->lastInsertId();
    }

    public function insertPanel($idKlaim, $namaPanel, $jenisPanel)
    {
        $sql = "INSERT INTO panel_kendaraan (IdKlaim, NamaPanel, JenisPanel) 
                VALUES (:idKlaim, :namaPanel, :jenisPanel)";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':idKlaim' => $idKlaim,
            ':namaPanel' => $namaPanel,
            ':jenisPanel' => $jenisPanel
        ]);
        return $this->conn->lastInsertId();
    }

    public function insertBatchMapping($batchId, $customId, $noKlaim)
    {
        $sql = "INSERT INTO batch_mapping (BatchId, CustomId, NoKlaim, Status) 
                VALUES (:batchId, :customId, :noKlaim, 'pending')";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':batchId' => $batchId,
            ':customId' => $customId,
            ':noKlaim' => $noKlaim
        ]);
        return $this->conn->lastInsertId();
    }

    public function updateBatchMapping($customId, $status, $responseJson)
    {
        $sql = "UPDATE batch_mapping 
                SET Status = :status, ResponseJson = :responseJson, UpdatedAt = NOW() 
                WHERE CustomId = :customId";
        $stmt = $this->conn->prepare($sql);
        return $stmt->execute([
            ':status' => $status,
            ':responseJson' => $responseJson,
            ':customId' => $customId
        ]);
    }

    public function insertAnalisaKlaim($idKlaim, $keterangan, $indikasiRekayasa)
    {
        $sql = "INSERT INTO analisa_klaim (IdKlaim, Keterangan, IndikasiRekayasa) 
                VALUES (:idKlaim, :keterangan, :indikasiRekayasa)";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':idKlaim' => $idKlaim,
            ':keterangan' => $keterangan,
            ':indikasiRekayasa' => $indikasiRekayasa
        ]);
        return $this->conn->lastInsertId();
    }

    public function getKlaimById($idKlaim)
    {
        $sql = "SELECT * FROM klaim_kendaraan WHERE id = :idKlaim";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':idKlaim' => $idKlaim]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function getPanelsByKlaim($idKlaim)
    {
        $sql = "SELECT * FROM panel_kendaraan WHERE IdKlaim = :idKlaim";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':idKlaim' => $idKlaim]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getBatchByCustomId($customId)
    {
        $sql = "SELECT * FROM batch_mapping WHERE CustomId = :customId";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':customId' => $customId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }
}
