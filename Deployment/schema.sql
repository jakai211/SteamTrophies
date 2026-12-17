CREATE DATABASE IF NOT EXISTS steamtrophies_deployment;
USE steamtrophies_deployment;

CREATE TABLE IF NOT EXISTS bundles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    upload_id CHAR(32) NOT NULL UNIQUE,
    vm_name VARCHAR(20) NOT NULL,
    version VARCHAR(50) NOT NULL,
    major_version INT UNSIGNED NOT NULL,
    minor_version INT UNSIGNED NOT NULL,
    patch_version INT UNSIGNED NOT NULL,
    patch_type VARCHAR(10) NOT NULL,
    uploaded_at BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    archive_path VARCHAR(512) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    UNIQUE KEY unique_vm_version (vm_name, version)
);