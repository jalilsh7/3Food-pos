<?php
/**
 * WooCommerce persistence and HTTP adapter helpers.
 * Route handlers keep API authorization/orchestration; this service owns
 * encrypted credentials, product-link persistence and remote HTTP requests.
 */
function threefood_wc_read(PDO $pdo, string $appKey): array {
    $raw = $pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_config' LIMIT 1")->fetchColumn();
    $stored = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($stored) || ($stored['version'] ?? 0) !== 1 || !function_exists('openssl_decrypt')) return [];
    $plain = openssl_decrypt(base64_decode((string)($stored['ciphertext'] ?? ''), true) ?: '', 'aes-256-gcm', hash('sha256', $appKey, true), OPENSSL_RAW_DATA, base64_decode((string)($stored['iv'] ?? ''), true) ?: '', base64_decode((string)($stored['tag'] ?? ''), true) ?: '', '3food-woocommerce-v1');
    $data = is_string($plain) ? json_decode($plain, true) : null;
    return is_array($data) ? $data : [];
}
function threefood_wc_save(PDO $pdo, array $data, string $appKey, int $actorId): void {
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('woocommerce_encryption_unavailable');
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'aes-256-gcm', hash('sha256', $appKey, true), OPENSSL_RAW_DATA, $iv, $tag, '3food-woocommerce-v1');
    if (!is_string($cipher)) throw new RuntimeException('woocommerce_encryption_failed');
    $payload = json_encode(['version'=>1,'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'ciphertext'=>base64_encode($cipher)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stmt = $pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_config','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,$actorId]);
}
function threefood_wc_request(array $cfg, string $method, string $endpoint, ?array $body = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('cURL روی هاست فعال نیست');
    $url = rtrim((string)$cfg['url'],'/') . '/wp-json/wc/v3/' . ltrim($endpoint,'/');
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERPWD=>(string)$cfg['key'].':'.(string)$cfg['secret'],CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>35,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    if ($payload !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,$payload);
    $raw = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
    if (!is_string($raw) || $status < 200 || $status >= 300) throw new RuntimeException('WooCommerce پاسخ معتبر نداد (HTTP '.$status.'). '.substr((string)$error,0,180));
    $decoded = json_decode($raw,true);
    if (!is_array($decoded)) throw new RuntimeException('پاسخ WooCommerce قابل خواندن نیست');
    return $decoded;
}

function threefood_wc_links_read(PDO $pdo): array {
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_product_links' LIMIT 1")->fetchColumn();
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:[];
}
function threefood_wc_links_save(PDO $pdo,array $links,int $actorId): void {
    $payload=json_encode($links,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_product_links','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,$actorId]);
}

/** Persist the result of the user's explicit WooCommerce connection check. */
function threefood_wc_connection_status_read(PDO $pdo): array {
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_connection_status' LIMIT 1")->fetchColumn();
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:[];
}
function threefood_wc_connection_status_save(PDO $pdo,array $status,int $actorId): void {
    $payload=json_encode($status,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_connection_status','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,$actorId]);
}

function threefood_wc_connection_status_auth_failure(PDO $pdo,Throwable $error,int $actorId): void {
    $message=$error->getMessage();
    if(strpos($message,'HTTP 401')===false&&strpos($message,'HTTP 403')===false)return;
    threefood_wc_connection_status_save($pdo,['state'=>'auth_failed','checkedAt'=>gmdate('c'),'message'=>'کلیدها یا مجوز دسترسی ووکامرس رد شده‌اند؛ اتصال را دوباره بررسی کنید.'], $actorId);
}
