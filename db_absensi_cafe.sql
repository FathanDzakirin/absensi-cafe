-- ============================================================================
-- DATABASE: Sistem Absensi Karyawan Cafe (Revisi v3 - Simpel: Wajib Jadwal + Selfie)
-- Aktor: 2 Aktor (Admin & Karyawan) | Tanpa GPS
-- Kompatibel dengan: MySQL 8.0+ dan MariaDB 10.4+ (XAMPP / Laragon / phpMyAdmin)
-- ============================================================================

SET NAMES utf8mb4;
SET TIME_ZONE = '+08:00'; -- Sesuaikan zona waktu cafe: +07:00 (WIB), +08:00 (WITA), +09:00 (WIT)

CREATE DATABASE IF NOT EXISTS `db_absensi_cafe`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `db_absensi_cafe`;

-- Bersihkan tabel lama jika melakukan import ulang
DROP TABLE IF EXISTS `pengajuan_izin`;
DROP TABLE IF EXISTS `absensi`;
DROP TABLE IF EXISTS `jadwal_shift`;
DROP TABLE IF EXISTS `pengaturan_cafe`;
DROP TABLE IF EXISTS `shifts`;
DROP TABLE IF EXISTS `users`;

-- ============================================================================
-- 1. TABEL `users` (Akun Admin dan Karyawan)
-- ============================================================================
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kode_karyawan` VARCHAR(20) NOT NULL,
  `nama_lengkap` VARCHAR(100) NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'Gunakan password_hash() & password_verify() di PHP',
  `role` ENUM('admin', 'karyawan') NOT NULL DEFAULT 'karyawan',
  `jabatan` ENUM('Owner/Admin', 'Head Barista', 'Barista', 'Kasir', 'Kitchen', 'Waiter') NOT NULL DEFAULT 'Barista',
  `no_hp` VARCHAR(20) DEFAULT NULL,
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = Aktif, 0 = Nonaktif',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_kode_karyawan` (`kode_karyawan`),
  UNIQUE KEY `uq_users_username` (`username`),
  KEY `idx_users_role_aktif` (`role`, `status_aktif`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 2. TABEL `shifts` (Master jam kerja / shift operasional cafe)
-- ============================================================================
CREATE TABLE `shifts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama_shift` VARCHAR(50) NOT NULL,
  `jam_masuk` TIME NOT NULL,
  `jam_pulang` TIME NOT NULL,
  `toleransi_terlambat_menit` SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  `melewati_tengah_malam` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 jika jam pulang lewat pukul 00:00',
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = Aktif, 0 = Nonaktif',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shifts_nama` (`nama_shift`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. TABEL `jadwal_shift` (Jadwal kerja karyawan yang diinput oleh Admin)
-- ============================================================================
CREATE TABLE `jadwal_shift` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `shift_id` INT UNSIGNED NOT NULL,
  `tanggal` DATE NOT NULL,
  `catatan` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_jadwal_user_tanggal` (`user_id`, `tanggal`),
  KEY `idx_jadwal_tanggal` (`tanggal`),
  KEY `idx_jadwal_shift_id` (`shift_id`),
  CONSTRAINT `fk_jadwal_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_jadwal_shift`
    FOREIGN KEY (`shift_id`) REFERENCES `shifts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. TABEL `absensi` (Clock-In & Clock-Out dengan Selfie, wajib sesuai Jadwal)
-- ============================================================================
CREATE TABLE `absensi` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `jadwal_id` BIGINT UNSIGNED NOT NULL COMMENT 'Wajib merujuk pada jadwal yang diinput Admin',
  `user_id` INT UNSIGNED NOT NULL,
  `tanggal` DATE NOT NULL,
  `waktu_masuk` DATETIME DEFAULT NULL,
  `foto_masuk` VARCHAR(255) DEFAULT NULL COMMENT 'Path foto selfie Clock-In',
  `waktu_pulang` DATETIME DEFAULT NULL,
  `foto_pulang` VARCHAR(255) DEFAULT NULL COMMENT 'Path foto selfie Clock-Out',
  `status_kehadiran` ENUM('hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alpha') NOT NULL DEFAULT 'hadir',
  `menit_terlambat` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_absensi_jadwal` (`jadwal_id`),
  UNIQUE KEY `uq_absensi_user_tanggal` (`user_id`, `tanggal`),
  KEY `idx_absensi_tanggal_status` (`tanggal`, `status_kehadiran`),
  CONSTRAINT `fk_absensi_jadwal`
    FOREIGN KEY (`jadwal_id`) REFERENCES `jadwal_shift` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_absensi_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `chk_absensi_waktu`
    CHECK (`waktu_pulang` IS NULL OR (`waktu_masuk` IS NOT NULL AND `waktu_pulang` >= `waktu_masuk`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 5. TABEL `pengajuan_izin` (Permohonan izin / sakit / cuti karyawan)
-- ============================================================================
CREATE TABLE `pengajuan_izin` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `jenis_izin` ENUM('izin', 'sakit', 'cuti') NOT NULL,
  `tanggal_mulai` DATE NOT NULL,
  `tanggal_selesai` DATE NOT NULL,
  `alasan` TEXT NOT NULL,
  `bukti_lampiran` VARCHAR(255) DEFAULT NULL COMMENT 'Path file surat dokter / bukti izin (opsional)',
  `status_persetujuan` ENUM('menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'menunggu',
  `catatan_admin` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_izin_user_status` (`user_id`, `status_persetujuan`),
  CONSTRAINT `fk_izin_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_izin_tanggal`
    CHECK (`tanggal_selesai` >= `tanggal_mulai`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- DATA AWAL (SEEDER)
-- Password default untuk login awal: password
-- ============================================================================

INSERT INTO `users` (
  `kode_karyawan`, `nama_lengkap`, `username`, `password_hash`, `role`, `jabatan`, `no_hp`, `status_aktif`
) VALUES
('ADM-001', 'Administrator Cafe', 'admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', 'Owner/Admin', '081234567890', 1),
('KRY-001', 'Rizky Pratama', 'rizky', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'karyawan', 'Barista', '081298765432', 1);

INSERT INTO `shifts` (
  `nama_shift`, `jam_masuk`, `jam_pulang`, `toleransi_terlambat_menit`, `melewati_tengah_malam`, `status_aktif`
) VALUES
('Opening (Pagi)', '07:00:00', '15:00:00', 15, 0, 1),
('Middle (Siang)', '12:00:00', '20:00:00', 15, 0, 1),
('Closing (Sore-Malam)', '15:00:00', '23:00:00', 15, 0, 1),
('Late Closing (Weekend)', '17:00:00', '01:00:00', 15, 1, 1);

-- Contoh jadwal hari ini untuk karyawan Rizky (Shift Opening)
INSERT INTO `jadwal_shift` (`user_id`, `shift_id`, `tanggal`, `catatan`)
VALUES (2, 1, CURDATE(), 'Jadwal hari pertama');
