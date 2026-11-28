# Local MySQL + Remote Managed MySQL + Cloudflare R2 Setup Guide

This guide configures **Option 3 (Hybrid Local MySQL + Remote Managed MySQL + Cloudflare R2)** for the Mombasa Mall Basement Parking System:

- **Local Edge PC (XAMPP MariaDB/MySQL):** Remains the `< 1 ms`, 100% offline-capable operational database for the basement gate (ANPR cameras, guard tablets, driver QR self check-in, thermal tickets).
- **Remote Managed MySQL (DigitalOcean, AWS RDS, Aiven, Railway, or VPS):** Stores mirrored parking sessions, registered vehicles, ALPR detections, hardware telemetry, and media metadata with TLS encryption.
- **Cloudflare R2 (S3-Compatible Object Storage):** Stores all compressed ANPR/gate pictures (10 GB free/month, \$0 egress fees) — MySQL stores only the R2 object keys and URLs, keeping queries fast forever.

---

## 1. Provision a Remote Managed MySQL Database

1. Create a MySQL 8+ (or MariaDB 10.6+) database on your chosen provider (e.g., DigitalOcean Managed MySQL, AWS RDS, Aiven, Railway).
2. Create a database named `mombasa_parking_cloud` (or your preferred name) and a dedicated user with read/write privileges on that database.
3. Download your provider's TLS CA certificate (optional if using `ssl_mode => 'required'`, recommended with `ssl_mode => 'verify_ca'`).
4. Schema tables (`cloud_users`, `cloud_parking_sessions`, `registered_vehicles`, `cloud_media_assets`, `cloud_edge_heartbeats`) are initialized automatically on first sync via `cloud/schema_init.php`, or you can import `cloud/schema_cloud.sql` manually.

---

## 2. Create a Cloudflare R2 Bucket & API Token

1. In the Cloudflare Dashboard, open **R2 Object Storage** and click **Create bucket** (e.g., `mombasa-parking-media`).
2. Note your **Account ID** from the R2 overview sidebar.
3. Go to **Manage R2 API Tokens → Create API token**:
   - Permissions: **Object Read & Write** scoped to `mombasa-parking-media`.
   - Copy the **Access Key ID** and **Secret Access Key**.
4. **Access mode (choose one):**
   - **Private Bucket (Recommended for plate/driver privacy):** Leave `public_base_url` empty (`''`). The remote dashboard (`cloud/index.php`) automatically generates short-lived (15-minute) AWS SigV4 presigned URLs for authorized management users.
   - **Custom CDN Domain:** Attach a custom domain (e.g., `https://media.mombasamall.co.ke`) to your R2 bucket and set `public_base_url` to that URL.

---

## 3. Configure Secrets on the Edge PC (`config/secrets.local.php`)

`config/secrets.local.php` is git-ignored so credentials are never committed to GitHub. Add or update these sections:

```php
<?php
return [
    'cloud_sync' => [
        'enabled'          => true,
        // 'direct_mysql' connects directly to Managed MySQL over TLS (no cPanel PHP ingest needed)
        // 'http' sends signed HMAC JSON batches to cloud/api/ingest.php
        // 'auto' tries HTTP first when configured, then falls back to cloud_db
        'transport'        => 'direct_mysql',
        'interval_minutes' => 1,
        'batch_size'       => 50,
    ],

    'cloud_db' => [
        'enabled'  => true,
        'host'     => 'your-managed-mysql-host.db.ondigitalocean.com',
        'port'     => 25060,
        'dbname'   => 'mombasa_parking_cloud',
        'username' => 'parking_sync',
        'password' => 'YOUR_STRONG_DB_PASSWORD',
        'ssl_mode' => 'required', // or 'verify_ca' with ssl_ca path below
        'ssl_ca'   => '',         // e.g. 'C:/xampp/htdocs/parking/config/ca-certificate.crt'
    ],

    'r2' => [
        'enabled'              => true,
        'account_id'           => 'YOUR_CLOUDFLARE_ACCOUNT_ID',
        'access_key_id'        => 'YOUR_R2_ACCESS_KEY_ID',
        'secret_access_key'    => 'YOUR_R2_SECRET_ACCESS_KEY',
        'bucket'               => 'mombasa-parking-media',
        'public_base_url'      => '', // Leave blank for private presigned URLs
        'key_prefix'           => 'snapshots',
        'compress_jpeg'        => true,
        'max_width'            => 1280,
        'jpeg_quality'         => 78,
        'local_retention_days' => 30, // Optional: delete local snapshots >30 days old ONLY after R2 upload is verified
    ],
];
```

You can also supply any of these values using environment variables (`PARKING_CLOUD_SYNC_TRANSPORT`, `PARKING_CLOUD_DB_ENABLED`, `PARKING_CLOUD_DB_HOST`, `PARKING_CLOUD_DB_PORT`, `PARKING_CLOUD_DB_NAME`, `PARKING_CLOUD_DB_USER`, `PARKING_CLOUD_DB_PASSWORD`, `PARKING_CLOUD_DB_SSL_MODE`, `PARKING_CLOUD_DB_SSL_CA`, `PARKING_R2_ENABLED`, `PARKING_R2_ACCOUNT_ID`, `PARKING_R2_ACCESS_KEY_ID`, `PARKING_R2_SECRET_ACCESS_KEY`, `PARKING_R2_BUCKET`, `PARKING_R2_PUBLIC_BASE_URL`).

---

## 4. Configure the Remote Portal (`cloud/config.cloud.local.php`)

On your remote web server hosting `/cloud/` (also git-ignored), point `cloud/config.cloud.local.php` to the same Managed MySQL and R2 credentials so the Executive Cloud Dashboard renders live records and entry/exit snapshots:

```php
<?php
return [
    'db' => [
        'host'     => 'your-managed-mysql-host.db.ondigitalocean.com',
        'port'     => 25060,
        'dbname'   => 'mombasa_parking_cloud',
        'username' => 'parking_cloud_web',
        'password' => 'YOUR_STRONG_DB_PASSWORD',
        'charset'  => 'utf8mb4',
        'ssl_mode' => 'required',
    ],
    'r2' => [
        'enabled'           => true,
        'account_id'        => 'YOUR_CLOUDFLARE_ACCOUNT_ID',
        'access_key_id'     => 'YOUR_R2_ACCESS_KEY_ID',
        'secret_access_key' => 'YOUR_R2_SECRET_ACCESS_KEY',
        'bucket'            => 'mombasa-parking-media',
        'public_base_url'   => '',
    ],
];
```

---

## 5. Test & Verify

Run the built-in unit test suite and trigger a manual sync from the Edge PC:

```powershell
C:\xampp\php\php.exe scripts\test_cloud_r2_storage.php
C:\xampp\php\php.exe workers\sync_worker.php
```
