-- Database: seedlocm_eticketing
-- User: seedlocm_ticket
-- Password:  btngc2026

-- Hapus tabel lama jika sudah ada (mencegah error saat run ulang)
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS peserta;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS jalur_wisata;
DROP TABLE IF EXISTS hari_libur;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS roles;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL, -- Super Admin, Admin Jalur, Bendahara
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role_id INT,
    jalur_id INT NULL, -- Untuk role 'Admin Jalur', menentukan jalur mana yang dikelola
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL,
    FOREIGN KEY (jalur_id) REFERENCES jalur_wisata(id) ON DELETE SET NULL
);

CREATE TABLE jalur_wisata (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama_jalur VARCHAR(255) NOT NULL,
    kuota_harian INT NOT NULL,
    min_pengunjung INT DEFAULT 4,
    status TINYINT(1) DEFAULT 1, -- 1 = Buka, 0 = Tutup
    harga_wni DECIMAL(10, 2) DEFAULT 0,
    harga_wni_weekend DECIMAL(10, 2) DEFAULT 0,
    harga_wna DECIMAL(10, 2) DEFAULT 0,
    harga_wna_weekend DECIMAL(10, 2) DEFAULT 0,
    harga_asuransi DECIMAL(10, 2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE hari_libur (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tanggal DATE UNIQUE NOT NULL,
    keterangan VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE bookings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kode_booking VARCHAR(50) UNIQUE NOT NULL,
    jalur_id INT,
    tanggal_masuk DATE NOT NULL,
    tanggal_keluar DATE NOT NULL,
    total_pembayaran DECIMAL(12, 2) DEFAULT 0,
    status_pembayaran ENUM('Pending', 'Paid', 'Expired') DEFAULT 'Pending',
    status_kunjungan VARCHAR(50) DEFAULT 'Booking',
    bukti_bayar VARCHAR(255) DEFAULT NULL,
    alasan_penolakan TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (jalur_id) REFERENCES jalur_wisata(id) ON DELETE RESTRICT
);

CREATE TABLE peserta (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT,
    jenis_identitas ENUM('KTP', 'SIM', 'Paspor', 'Kartu Pelajar') NOT NULL,
    no_identitas VARCHAR(50) NOT NULL,
    nama_lengkap VARCHAR(255) NOT NULL,
    tanggal_lahir DATE NOT NULL,
    jenis_kelamin ENUM('L', 'P') NOT NULL,
    alamat_asal TEXT NOT NULL,
    kewarganegaraan ENUM('WNI', 'WNA') DEFAULT 'WNI',
    is_ketua TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
);

-- Insert Role Default
INSERT INTO roles (name) VALUES 
('Super Admin'), 
('Admin Jalur'), 
('Bendahara');

-- Insert Dummy Jalur Wisata agar form di index.php bisa langsung dites
INSERT INTO jalur_wisata (nama_jalur, kuota_harian, status, harga_wni, harga_wna, harga_asuransi) 
VALUES ('Jalur Pendakian Palutungan', 50, 1, 50000, 150000, 10000);
