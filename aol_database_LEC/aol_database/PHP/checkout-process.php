<?php
session_start();
include("config.php");

if (!isset($_SESSION['valid'])) {
    die("Akses ditolak. Silakan login user terlebih dahulu.");
}

$id_user = $_SESSION['valid']; 

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $bank = $_POST['bank'] ?? '';
    $cart_json = $_POST['cart'] ?? '[]';
    $cart = json_decode($cart_json, true);

    if (empty($cart)) {
        die("Keranjang belanja kosong.");
    }

    $id_metode = 1; 
    $stmtMetode = mysqli_prepare($con, "SELECT id_metode FROM metode_pembayaran WHERE nama_metode = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtMetode, "s", $bank);
    mysqli_stmt_execute($stmtMetode);
    $resMetode = mysqli_stmt_get_result($stmtMetode);
    
    if ($row = mysqli_fetch_assoc($resMetode)) {
        $id_metode = $row['id_metode'];
    }
    mysqli_stmt_close($stmtMetode);

    $id_transaksi = "TRX-" . date("ym") . "-" . strtoupper(substr(md5(uniqid()), 0, 6));

    $total_belanja_final = 0; 
    $invalid_product_ids = [];
    
    $stmtCheck = mysqli_prepare($con, "SELECT harga FROM produk WHERE id_produk = ?");

    foreach ($cart as $item) {
        $id_produk = $item['id'];
        $qty = intval($item['quantity']);
        $harga_diskon = floatval($item['price']); 

        mysqli_stmt_bind_param($stmtCheck, "s", $id_produk);
        mysqli_stmt_execute($stmtCheck);
        mysqli_stmt_store_result($stmtCheck);

        if (mysqli_stmt_num_rows($stmtCheck) == 0) {
            $invalid_product_ids[] = $id_produk;
        } else {
            $total_belanja_final += ($harga_diskon * $qty);
        }
    }
    mysqli_stmt_close($stmtCheck);

    if (!empty($invalid_product_ids)) {
        die("Terjadi kesalahan sistem. Transaksi dibatalkan: ID Produk tidak valid: " . implode(", ", $invalid_product_ids));
    }
    
    $total_bayar = $total_belanja_final; 
    

    mysqli_begin_transaction($con);

    try {
        $sqlTrans = "INSERT INTO transaksi 
             (id_transaksi, id_user, id_admin, id_metode, tanggal_transaksi, total_belanja, total_bayar, status_pembayaran) 
             VALUES (?, ?, NULL, ?, NOW(), ?, ?, 'unpaid')";
        
        $stmtTrans = mysqli_prepare($con, $sqlTrans);
        
        mysqli_stmt_bind_param($stmtTrans, "ssidd", 
            $id_transaksi, 
            $id_user, 
            $id_metode, 
            $total_belanja_final, 
            $total_bayar
        );
        mysqli_stmt_execute($stmtTrans);
        mysqli_stmt_close($stmtTrans);

        foreach ($cart as $item) {
            $id_produk = $item['id'];
            $qty = intval($item['quantity']);

            $call_proc = "CALL tambah_item_belanja(?, ?, ?)";
            $stmtCall = mysqli_prepare($con, $call_proc);
            
            mysqli_stmt_bind_param($stmtCall, "ssi", 
                $id_transaksi, 
                $id_produk, 
                $qty
            );
            
            if (!mysqli_stmt_execute($stmtCall)) {
                throw new Exception("Gagal eksekusi item detail produk $id_produk: " . mysqli_stmt_error($stmtCall));
            }
            
            mysqli_stmt_close($stmtCall);
            
            while (mysqli_more_results($con) && mysqli_next_result($con)) {
            }
        }

        mysqli_commit($con);

        echo "<script>
            window.location.href = '../HTML/checkout.php?success=1&id=" . $id_transaksi . "';
        </script>";
        exit;

    } catch (Exception $e) {
        mysqli_rollback($con);
        
        while (mysqli_more_results($con) && mysqli_next_result($con)) {
        }
        
        die("Terjadi kesalahan sistem. Transaksi dibatalkan: " . $e->getMessage());
    }
}
?>