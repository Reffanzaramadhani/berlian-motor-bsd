<?php
ini_set('display_errors', 0);
error_reporting(E_ALL);
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$host = "localhost";
$username = "root";
$password = ""; 
$database = "db_berlian_motor";
$conn = new mysqli($host, $username, $password, $database);

if ($conn->connect_error) {
    echo json_encode(["status" => "error", "message" => "Database terputus: " . $conn->connect_error]);
    exit();
}

function audit_log($conn, $username, $action, $details = null) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $stmt = $conn->prepare("INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssss", $username, $action, $details, $ip);
    @$stmt->execute();
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($action) {

    case 'login':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("SELECT password, role, username FROM user WHERE username = ? AND status = 'active'");
            $stmt->bind_param("s", $data['username']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                // Catatan: Fallback === dibiarkan agar akun lama dari dump SQL (admin/owner) tetap bisa login. 
                // Hapus kondisi "|| $data['password'] === $row['password']" untuk produksi nyata.
                if (password_verify($data['password'], $row['password']) || $data['password'] === $row['password']) {
                    audit_log($conn, $data['username'], "LOGIN_SUCCESS", "Login berhasil");
                    echo json_encode(["status" => "success", "role" => $row['role'], "username" => $data['username']]);
                } else {
                    audit_log($conn, $data['username'], "LOGIN_FAILED", "Password salah");
                    echo json_encode(["status" => "error", "message" => "Kata sandi akun salah!"]);
                }
            } else {
                audit_log($conn, $data['username'], "LOGIN_FAILED", "Username tidak ditemukan");
                echo json_encode(["status" => "error", "message" => "Username tidak terdaftar!"]);
            }
        }
        break;

    case 'update_password':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $hashedPassword = password_hash($data['password'], PASSWORD_BCRYPT);
            $stmt = $conn->prepare("UPDATE user SET password = ? WHERE username = ?");
            $stmt->bind_param("ss", $hashedPassword, $data['username']);
            if ($stmt->execute()) {
                audit_log($conn, $data['username'], "UPDATE_PASSWORD", "Password diubah");
                echo json_encode(["status" => "success"]);
            } else {
                echo json_encode(["status" => "error", "message" => $conn->error]);
            }
        }
        break;

    case 'get_initial_data':
        $parts = [];
        $resParts = $conn->query("SELECT id_sparepart AS id, kode_sparepart AS kode, nama_sparepart AS nama, kategori, harga, stok, gambar AS img FROM sparepart ORDER BY id_sparepart DESC");
        while ($row = $resParts->fetch_assoc()) { $row['harga']=(int)$row['harga']; $row['stok']=(int)$row['stok']; $parts[]=$row; }
        
        $mekaniks = [];
      $resMek = $conn->query("SELECT id_mekanik AS id, nama_mekanik AS nama, posisi, total_servis AS totalServis, total_komisi AS totalKomisi FROM mekanik");
        
        $expenses = [];
        $resExp = $conn->query("SELECT id_pengeluaran AS id, DATE_FORMAT(tanggal, '%Y-%m-%d') AS tanggal, kategori, keterangan, nominal FROM pengeluaran ORDER BY tanggal DESC");
        while ($row = $resExp->fetch_assoc()) { $row['nominal']=(int)$row['nominal']; $expenses[]=$row; }
        
        $transactions = [];
        $resTrx = $conn->query("SELECT kode_transaksi AS id, DATE_FORMAT(tanggal, '%Y-%m-%d') AS tanggal, customer, no_hp AS phone, tipe_mobil AS mobil, plat_nomor AS plat, total, diskon, metode_pembayaran AS metode, uang_bayar AS uangBayar, kembalian, mekanik FROM transaksi ORDER BY tanggal DESC");
        while ($row = $resTrx->fetch_assoc()) {
            $row['total']=(int)$row['total']; $row['diskon']=(int)$row['diskon']; $row['uangBayar']=(int)$row['uangBayar']; $row['kembalian']=(int)$row['kembalian'];
            $kodeTrx=$row['id']; $items=[];
            $stmtDetail=$conn->prepare("SELECT d.nama_item_jasa AS nama, d.jumlah AS qty, d.harga, d.is_jasa AS isService FROM detail_transaksi d JOIN transaksi t ON d.id_transaksi = t.id_transaksi WHERE t.kode_transaksi = ?");
            $stmtDetail->bind_param("s", $kodeTrx); $stmtDetail->execute(); $resDetail=$stmtDetail->get_result();
            while ($dRow=$resDetail->fetch_assoc()) { $dRow['qty']=(int)$dRow['qty']; $dRow['harga']=(int)$dRow['harga']; $dRow['isService']=(bool)$dRow['isService']; $items[]=$dRow; }
            $row['items']=$items; $transactions[]=$row;
        }
        echo json_encode(["status"=>"success","spareparts"=>$parts,"mekaniks"=>$mekaniks,"expenses"=>$expenses,"transactions"=>$transactions]);
        break;

    case 'add_sparepart':
        $kode = $_POST['kode'] ?? '';
        $nama = $_POST['nama'] ?? '';
        $kategori = $_POST['kategori'] ?? '';
        $harga = intval($_POST['harga'] ?? 0);
        $stok = intval($_POST['stok'] ?? 0);
        $imgUrl = 'https://images.unsplash.com/photo-1486006920555-c77dce18193b?auto=format&fit=crop&w=150&q=80';
        
        if (isset($_FILES['img']) && $_FILES['img']['error'] === UPLOAD_ERR_OK) {
            $dir = __DIR__ . '/uploads/';
            if (!is_dir($dir)) mkdir($dir, 0777, true);
            $ext = pathinfo($_FILES['img']['name'], PATHINFO_EXTENSION);
            $filename = time() . '_' . uniqid() . '.' . $ext;
            if (move_uploaded_file($_FILES['img']['tmp_name'], $dir . $filename)) {
                $imgUrl = 'http://' . $_SERVER['HTTP_HOST'] . '/berlian-motor/uploads/' . $filename; // Disesuaikan dengan struktur localhost
            }
        }
        $stmt = $conn->prepare("INSERT INTO sparepart (kode_sparepart, nama_sparepart, kategori, harga, stok, gambar) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssiis", $kode, $nama, $kategori, $harga, $stok, $imgUrl);
        if ($stmt->execute()) echo json_encode(["status" => "success", "id" => $conn->insert_id]);
        else echo json_encode(["status" => "error", "message" => $conn->error]);
        break;

    case 'update_sparepart':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("UPDATE sparepart SET kode_sparepart=?, nama_sparepart=?, kategori=?, harga=?, stok=? WHERE id_sparepart=?");
            $stmt->bind_param("sssiii", $data['kode'], $data['nama'], $data['kategori'], $data['harga'], $data['stok'], $data['id']);
            if ($stmt->execute()) {
                echo json_encode(["status" => "success"]);
            } else {
                echo json_encode(["status" => "error", "message" => $conn->error]);
            }
        }
        break;

    case 'delete_sparepart':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("DELETE FROM sparepart WHERE id_sparepart = ?");
            $stmt->bind_param("i", $data['id']);
            if ($stmt->execute()) echo json_encode(["status" => "success"]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'restock_sparepart':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("UPDATE sparepart SET stok = stok + 10 WHERE id_sparepart = ?");
            $stmt->bind_param("i", $data['id']);
            if ($stmt->execute()) echo json_encode(["status" => "success"]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'add_expense':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("INSERT INTO pengeluaran (kategori, keterangan, nominal, tanggal, id_user) VALUES (?, ?, ?, ?, 1)");
            $stmt->bind_param("ssis", $data['kategori'], $data['keterangan'], $data['nominal'], $data['tanggal']);
            if ($stmt->execute()) echo json_encode(["status" => "success", "id" => $conn->insert_id]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'delete_expense':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("DELETE FROM pengeluaran WHERE id_pengeluaran = ?");
            $stmt->bind_param("i", $data['id']);
            if ($stmt->execute()) echo json_encode(["status" => "success"]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'add_mekanik':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
$stmt = $conn->prepare("INSERT INTO mekanik (nama_mekanik, posisi) VALUES (?, ?)");
$stmt->bind_param("ss", $data['nama'], $data['posisi']);
            if ($stmt->execute()) echo json_encode(["status" => "success", "id" => $conn->insert_id]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
    
        }
        break;
    
    case 'update_expense':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $stmt = $conn->prepare("UPDATE pengeluaran SET kategori=?, keterangan=?, nominal=?, tanggal=? WHERE id_pengeluaran=?");
            $stmt->bind_param("ssisi", $data['kategori'], $data['keterangan'], $data['nominal'], $data['tanggal'], $data['id']);
            if ($stmt->execute()) echo json_encode(["status" => "success"]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'update_mekanik':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
$stmt = $conn->prepare("UPDATE mekanik SET nama_mekanik=? WHERE id_mekanik=?");
$stmt->bind_param("si", $data['nama'], $data['id']);
            if ($stmt->execute()) echo json_encode(["status" => "success"]);
            else echo json_encode(["status" => "error", "message" => $conn->error]);
        }
        break;

    case 'checkout_cart':
        $data = json_decode(file_get_contents("php://input"), true);
        if ($data) {
            $conn->begin_transaction();
            try {
                // Insert transaksi utama
                $subtotal = $data['total'] + $data['diskon'];
                $id_user = 1; // Ganti dengan ID user yang login jika ada session
                $stmt = $conn->prepare("INSERT INTO transaksi 
                    (kode_transaksi, id_user, customer, no_hp, tipe_mobil, plat_nomor, tanggal, subtotal, diskon, total, metode_pembayaran, uang_bayar, kembalian, mekanik) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("sissssddddsdds", 
                    $data['id'], $id_user,
                    $data['customer'], $data['phone'], $data['mobil'], $data['plat'], $data['tanggal'],
                    $subtotal, $data['diskon'], $data['total'], $data['metode'],
                    $data['uangBayar'], $data['kembalian'], $data['mekanik']
                );
                $stmt->execute();
                $idTransaksi = $conn->insert_id;

                // Proses detail transaksi & update stok/komisi
                $totalKomisiMekanik = 0;
                foreach ($data['items'] as $item) {
                    $isJasa = $item['isService'] ? 1 : 0;
                    $stmtDetail = $conn->prepare("INSERT INTO detail_transaksi 
                        (id_transaksi, nama_item_jasa, jumlah, harga, is_jasa) 
                        VALUES (?, ?, ?, ?, ?)");
                    $stmtDetail->bind_param("isiii", $idTransaksi, $item['nama'], $item['qty'], $item['harga'], $isJasa);
                    $stmtDetail->execute();

                    if (!$isJasa) {
                        // Kurangi stok sparepart (cari berdasarkan nama)
                        $stmtPart = $conn->prepare("SELECT id_sparepart, stok FROM sparepart WHERE nama_sparepart = ?");
                        $stmtPart->bind_param("s", $item['nama']);
                        $stmtPart->execute();
                        $resPart = $stmtPart->get_result();
                        if ($rowPart = $resPart->fetch_assoc()) {
                            $newStok = $rowPart['stok'] - $item['qty'];
                            if ($newStok < 0) {
                                throw new Exception("Stok tidak mencukupi untuk: " . $item['nama']);
                            }
                            $stmtUpdate = $conn->prepare("UPDATE sparepart SET stok = ? WHERE id_sparepart = ?");
                            $stmtUpdate->bind_param("ii", $newStok, $rowPart['id_sparepart']);
                            $stmtUpdate->execute();
                        }
                    } else {
                        // Akumulasi komisi mekanik (10% dari harga jasa)
                        $totalKomisiMekanik += $item['harga'] * $item['qty'] * 0.10;
                    }
                }

                // Update mekanik (total_servis +1, total_komisi + komisi)
                if ($data['mekanik'] !== '-') {
                    $stmtMek = $conn->prepare("UPDATE mekanik 
                        SET total_servis = total_servis + 1, 
                            total_komisi = total_komisi + ? 
                        WHERE nama_mekanik = ?");
                    $stmtMek->bind_param("ds", $totalKomisiMekanik, $data['mekanik']);
                    $stmtMek->execute();
                }

                $conn->commit();
                echo json_encode(["status" => "success"]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            }
        }
        break;
}
$conn->close();
?>