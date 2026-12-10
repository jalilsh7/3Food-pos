<?php
// Route module loaded in the API dispatcher scope to preserve shared request context.
function threefood_sms_gateway_read(PDO $pdo, array $fallback, string $appKey): array {
    $row = $pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='sms_gateway_config' LIMIT 1")->fetchColumn();
    if (is_string($row) && $row !== '') {
        $stored = json_decode($row, true);
        if (is_array($stored) && ($stored['version'] ?? 0) === 1 && function_exists('openssl_decrypt')) {
            $key = hash('sha256', $appKey, true);
            $plain = openssl_decrypt(
                base64_decode((string)($stored['ciphertext'] ?? ''), true) ?: '',
                'aes-256-gcm',
                $key,
                OPENSSL_RAW_DATA,
                base64_decode((string)($stored['iv'] ?? ''), true) ?: '',
                base64_decode((string)($stored['tag'] ?? ''), true) ?: '',
                '3food-sms-gateway-v1'
            );
            $decoded = is_string($plain) ? json_decode($plain, true) : null;
            if (is_array($decoded)) return $decoded;
        }
    }
    return [
        'enabled' => (($fallback['provider'] ?? 'none') === 'national_payamak'),
        'username' => (string)($fallback['username'] ?? ''),
        'apiKey' => (string)($fallback['api_key'] ?? ''),
        'sender' => (string)($fallback['sender'] ?? ''),
        'fromSupportOne' => (string)($fallback['from_support_one'] ?? ''),
        'fromSupportTwo' => (string)($fallback['from_support_two'] ?? ''),
        'inboxLocation' => (string)($fallback['inbox_location'] ?? ''),
        'inboxFrom' => (string)($fallback['inbox_from'] ?? ''),
    ];
}

function threefood_sms_gateway_save(PDO $pdo, array $gateway, array $config, int $actorId): void {
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('sms_encryption_unavailable');
    $key = hash('sha256', (string)($config['app_key'] ?? ''), true);
    $iv = random_bytes(12);
    $plain = json_encode($gateway, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '3food-sms-gateway-v1');
    if (!is_string($cipher)) throw new RuntimeException('sms_encryption_failed');
    $payload = json_encode(['version'=>1,'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'ciphertext'=>base64_encode($cipher)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stmt = $pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('sms_gateway_config','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload, $actorId]);
}
if ($path === '/sms/diagnostics' && $method === 'GET') {
    require_role($pdo, ['manager']);
    $payloadRaw = $pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='sms_gateway_config' LIMIT 1")->fetchColumn();
    $storedExists = is_string($payloadRaw) && $payloadRaw !== '';
    $stored = $storedExists ? json_decode((string)$payloadRaw, true) : null;
    $jsonValid = is_array($stored);
    $versionSupported = $jsonValid && (int)($stored['version'] ?? 0) === 1;
    $opensslAvailable = function_exists('openssl_decrypt');
    $decryptionSucceeded = false;
    $storedGateway = null;
    $decryptError = null;
    if ($versionSupported && $opensslAvailable) {
        $key = hash('sha256', (string)($config['app_key'] ?? ''), true);
        $ciphertext = base64_decode((string)($stored['ciphertext'] ?? ''), true);
        $iv = base64_decode((string)($stored['iv'] ?? ''), true);
        $tag = base64_decode((string)($stored['tag'] ?? ''), true);
        if ($ciphertext !== false && $iv !== false && $tag !== false && strlen($iv) === 12 && strlen($tag) === 16) {
            $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '3food-sms-gateway-v1');
            $decoded = is_string($plain) ? json_decode($plain, true) : null;
            if (is_array($decoded)) {
                $decryptionSucceeded = true;
                $storedGateway = $decoded;
            } else {
                $decryptError = 'authentication_or_payload_invalid';
            }
        } else {
            $decryptError = 'encrypted_payload_malformed';
        }
    }
    $fallback = $config['sms'] ?? [];
    $gateway = is_array($storedGateway) ? $storedGateway : [
        'enabled' => (($fallback['provider'] ?? 'none') === 'national_payamak'),
        'username' => (string)($fallback['username'] ?? ''),
        'apiKey' => (string)($fallback['api_key'] ?? ''),
        'sender' => (string)($fallback['sender'] ?? ''),
        'inboxLocation' => (string)($fallback['inbox_location'] ?? ''),
        'inboxFrom' => (string)($fallback['inbox_from'] ?? ''),
    ];
    $serviceReady = !empty($gateway['enabled'])
        && trim((string)($gateway['username'] ?? '')) !== ''
        && trim((string)($gateway['apiKey'] ?? '')) !== '';
    $standardReady = $serviceReady && trim((string)($gateway['sender'] ?? '')) !== '';
    $reason = 'ready';
    if (empty($gateway['enabled'])) $reason = 'gateway_disabled';
    elseif (trim((string)($gateway['username'] ?? '')) === '') $reason = 'username_missing';
    elseif (trim((string)($gateway['apiKey'] ?? '')) === '') $reason = 'api_key_missing';
    elseif (!$standardReady) $reason = 'service_ready_standard_sender_missing';
    if ($storedExists && (!$jsonValid || !$versionSupported || !$opensslAvailable || !$decryptionSucceeded)) {
        $reason = 'encrypted_settings_unreadable_fallback_used';
    }
    json_response([
        'ok'=>true,
        'generatedAt'=>gmdate('c'),
        'provider'=>'national_payamak',
        'storageSource'=>$decryptionSucceeded ? 'encrypted_database' : 'config_fallback',
        'storedPayloadExists'=>$storedExists,
        'storedPayloadJsonValid'=>$jsonValid,
        'storedPayloadVersionSupported'=>$versionSupported,
        'opensslDecryptAvailable'=>$opensslAvailable,
        'decryptionSucceeded'=>$decryptionSucceeded,
        'decryptError'=>$decryptError,
        'enabled'=>(bool)($gateway['enabled'] ?? false),
        'usernamePresent'=>trim((string)($gateway['username'] ?? '')) !== '',
        'apiKeyPresent'=>trim((string)($gateway['apiKey'] ?? '')) !== '',
        'senderPresent'=>trim((string)($gateway['sender'] ?? '')) !== '',
        'serviceReady'=>$serviceReady,
        'standardReady'=>$standardReady,
        'reason'=>$reason,
        'note'=>'No credentials, API keys, recipient numbers, or message contents are included.',
    ]);
}

if ($path === '/sms/settings' && $method === 'GET') {
    require_role($pdo, ['manager']);
    $gateway = threefood_sms_gateway_read($pdo, $config['sms'] ?? [], (string)($config['app_key'] ?? ''));
    json_response(['ok'=>true,'enabled'=>(bool)($gateway['enabled']??false),'username'=>(string)($gateway['username']??''),'hasApiKey'=>trim((string)($gateway['apiKey']??''))!=='','sender'=>(string)($gateway['sender']??''),'fromSupportOne'=>(string)($gateway['fromSupportOne']??''),'fromSupportTwo'=>(string)($gateway['fromSupportTwo']??''),'inboxLocation'=>(string)($gateway['inboxLocation']??''),'inboxFrom'=>(string)($gateway['inboxFrom']??''),'inboxConfigured'=>is_numeric($gateway['inboxLocation']??null)]);
}
if ($path === '/sms/settings' && $method === 'POST') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $body = request_json();
    $old = threefood_sms_gateway_read($pdo, $config['sms'] ?? [], (string)($config['app_key'] ?? ''));
    $enabled = ($body['enabled'] ?? false) === true;
    $username = trim((string)($body['username'] ?? ''));
    $apiKey = trim((string)($body['apiKey'] ?? ''));
    if ($apiKey === '') $apiKey = (string)($old['apiKey'] ?? '');
    $sender = trim((string)($body['sender'] ?? ''));
    $fromSupportOne = trim((string)($body['fromSupportOne'] ?? ($old['fromSupportOne'] ?? '')));
    $fromSupportTwo = trim((string)($body['fromSupportTwo'] ?? ($old['fromSupportTwo'] ?? '')));
    $inboxLocation = trim((string)($body['inboxLocation'] ?? ($old['inboxLocation'] ?? '')));
    $inboxFrom = trim((string)($body['inboxFrom'] ?? ($old['inboxFrom'] ?? '')));
    if (($enabled && ($username === '' || $apiKey === '')) ||
        strlen($username)>120 || strlen($apiKey)>500 || strlen($sender)>40 || strlen($fromSupportOne)>40 || strlen($fromSupportTwo)>40 || ($inboxLocation!=='' && (!ctype_digit($inboxLocation) || (int)$inboxLocation>99)) || strlen($inboxFrom)>40) {
        json_response(['ok'=>false,'error'=>'invalid_sms_settings','message'=>'برای ارسال الگوی خدماتی، نام کاربری و API Key معتبر لازم است'],422);
    }
    $newGateway = ['enabled'=>$enabled,'username'=>$username,'apiKey'=>$apiKey,'sender'=>$sender,'fromSupportOne'=>$fromSupportOne,'fromSupportTwo'=>$fromSupportTwo,'inboxLocation'=>$inboxLocation,'inboxFrom'=>$inboxFrom];
    try {
        threefood_sms_gateway_save($pdo, $newGateway, $config, (int)$actor['id']);
        audit($pdo, (int)$actor['id'], 'sms_gateway_settings_updated', 'sms', null, ['enabled'=>$enabled,'username_set'=>$username!=='','api_key_set'=>$apiKey!=='','api_key_used_for_auth'=>$apiKey!=='']);
        json_response(['ok'=>true,'saved'=>true,'hasApiKey'=>$apiKey!=='']);
    } catch (Throwable $e) {
        error_log('[PersiaCoder POS] SMS settings save failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'sms_settings_save_failed','message'=>'ذخیره امن تنظیمات پیامک انجام نشد'],500);
    }
}

if ($method === 'POST' && $path === '/sms/birthday-sync') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $sms = array_merge($config['sms'] ?? [], threefood_sms_gateway_read($pdo, $config['sms'] ?? [], (string)($config['app_key'] ?? '')));
    $sms['inbox_location'] = $sms['inboxLocation'] ?? ($sms['inbox_location'] ?? null);
    $sms['inbox_from'] = $sms['inboxFrom'] ?? ($sms['inbox_from'] ?? '');
    $username = trim((string)($sms['username'] ?? ''));
    $apiKey = trim((string)($sms['apiKey'] ?? ''));
    $location = $sms['inbox_location'] ?? null;
    $from = trim((string)($sms['inbox_from'] ?? ''));
    $index = trim((string)($sms['inbox_index'] ?? '1'));
    $count = (int)($sms['inbox_count'] ?? 50);
    if (empty($sms['enabled']) || $username === '' || $apiKey === ''
        || !is_numeric($location) || (int)$location < 0 || (int)$location > 99
        || !preg_match('/^[0-9]{1,12}$/D', $index) || $count < 1 || $count > 100) {
        json_response(['ok' => false, 'error' => 'sms_inbox_not_configured', 'message' => 'تنظیم صندوق ورودی پیامک در تنظیمات فروشگاه کامل نیست'], 503);
    }
    $endpoint = 'https://rest.payamak-panel.com/api/SendSMS/GetMessages';
    $fields = [
        'UserName' => $username,
        'PassWord' => $apiKey,
        'Location' => (string)(int)$location,
        'From' => $from,
        'Index' => $index,
        'Count' => (string)$count,
    ];
    try {
        $body = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($raw === false || $status < 200 || $status >= 300) {
                throw new RuntimeException('sms_provider_http_error:' . $status . ':' . substr($curlError, 0, 120));
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                    'content' => $body,
                    'timeout' => 20,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $raw = file_get_contents($endpoint, false, $context);
            $statusLine = $http_response_header[0] ?? '';
            if ($raw === false || preg_match('/\s2[0-9]{2}\s/', $statusLine) !== 1) {
                throw new RuntimeException('sms_provider_http_error');
            }
        }
        $messages = threefood_parse_payamak_inbox_response((string)$raw);
        $pdo->beginTransaction();
        $insertInbox = $pdo->prepare('INSERT IGNORE INTO pos_records (id, resource, payload, updated_by) VALUES (?, ?, ?, ?)');
        $findCustomers = $pdo->query("SELECT id, payload FROM pos_records WHERE resource = 'customers' FOR UPDATE")->fetchAll();
        $processed = 0;
        $duplicates = 0;
        $updated = 0;
        $unmatched = 0;
        $ignored = 0;
        foreach ($messages as $message) {
            $sender = threefood_normalize_iran_mobile($message['sender']);
            $providerId = $message['provider_id'];
            $dedupeSource = $providerId !== null
                ? 'provider:' . $providerId
                : 'fallback:' . ($sender ?? $message['sender']) . '|' . $message['text'] . '|' . ($message['received_at'] ?? '');
            $inboxId = 'in_' . substr(hash('sha256', $dedupeSource), 0, 60);
            $birthday = threefood_parse_birthday_sms($message['text']);
            $inbox = [
                'id' => $inboxId,
                'providerId' => $providerId,
                'sender' => $sender ?? $message['sender'],
                'receivedAt' => $message['received_at'],
                'birthday' => $birthday,
                'status' => 'received',
                'processedAt' => gmdate('c'),
            ];
            $insertInbox->execute([$inboxId, 'sms_inbox', json_encode($inbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int)$actor['id']]);
            if ($insertInbox->rowCount() === 0) {
                $duplicates++;
                continue;
            }
            $processed++;
            if ($birthday === null || $sender === null) {
                $inbox['status'] = 'ignored_unrecognized';
                $ignored++;
            } else {
                $matches = [];
                foreach ($findCustomers as $customerRow) {
                    $customer = json_decode((string)$customerRow['payload'], true);
                    if (!is_array($customer)) continue;
                    if (threefood_normalize_iran_mobile((string)($customer['phone'] ?? '')) === $sender) {
                        $matches[] = [$customerRow['id'], $customer];
                    }
                }
                if (count($matches) !== 1) {
                    $inbox['status'] = count($matches) === 0 ? 'customer_not_found' : 'ambiguous_customer';
                    $unmatched++;
                } else {
                    [$customerId] = $matches[0];
                    // Re-read the locked row for each reply so a second SMS in
                    // this same batch cannot overwrite a birthday saved earlier.
                    $currentCustomerQuery = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'customers' AND id = ? FOR UPDATE");
                    $currentCustomerQuery->execute([(string)$customerId]);
                    $currentCustomerRaw = $currentCustomerQuery->fetchColumn();
                    $customer = is_string($currentCustomerRaw) ? json_decode($currentCustomerRaw, true) : null;
                    if (!is_array($customer) || trim((string)($customer['birthday'] ?? '')) !== '') {
                        $inbox['status'] = 'birthday_already_set';
                        $ignored++;
                    } else {
                        $customer['birthday'] = $birthday;
                        $customerPayload = json_encode($customer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                        $saveCustomer = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'customers' AND id = ?");
                        $saveCustomer->execute([$customerPayload, (int)$actor['id'], (string)$customerId]);
                        $inbox['status'] = 'birthday_saved';
                        $updated++;
                        audit($pdo, (int)$actor['id'], 'customer_birthday_received_by_sms', 'customer', (string)$customerId, ['inbox_id' => $inboxId]);
                    }
                }
            }
            $saveInbox = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'sms_inbox' AND id = ?");
            $saveInbox->execute([json_encode($inbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int)$actor['id'], $inboxId]);
        }
        $pdo->commit();
        json_response(['ok' => true, 'received' => count($messages), 'processed' => $processed, 'duplicates' => $duplicates, 'birthdays_saved' => $updated, 'unmatched' => $unmatched, 'ignored' => $ignored]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[PersiaCoder POS] Birthday SMS inbox sync failed: ' . $e->getMessage());
        $unsupported = str_starts_with($e->getMessage(), 'sms_inbox_');
        json_response([
            'ok' => false,
            'error' => $unsupported ? 'sms_inbox_format_unsupported' : 'sms_inbox_sync_failed',
            'message' => $unsupported ? 'ساختار پاسخ صندوق پیامک با قالب پشتیبانی‌شده مطابقت ندارد؛ هیچ تغییری در مشتریان ثبت نشد' : 'دریافت یا پردازش پیامک‌های ورودی انجام نشد',
        ], $unsupported ? 502 : 502);
    }
}

if ($method === 'POST' && $path === '/sms/send') {
    $actor = require_role($pdo, ['manager', 'cashier']);
    require_csrf();
    $body = request_json();
    $to = preg_replace('/[^0-9+]/', '', (string)($body['to'] ?? ''));
    $message = trim((string)($body['text'] ?? ''));
    $bodyId = trim((string)($body['bodyId'] ?? ''));
    $event = trim((string)($body['event'] ?? 'manual'));
    $variables = $body['variables'] ?? [];
    $testMode = (string)($body['testMode'] ?? '');
    $customerId = trim((string)($body['customerId'] ?? ''));
    $consentEvents = ['campaign','birthday_prompt'];
    $statusEvents = ['order_created','order_preparing','order_ready','order_dispatched','order_delivered','order_cancelled','order_invoice'];
    $knownEvents = array_merge(['manual'], $consentEvents, $statusEvents);
    if (!in_array($event, $knownEvents, true)) {
        json_response(['ok'=>false,'error'=>'invalid_sms_event','message'=>'نوع رویداد پیامک معتبر نیست'],422);
    }
    if (($event === 'manual' || in_array($event, $consentEvents, true)) && $actor['role'] !== 'manager') {
        json_response(['ok'=>false,'error'=>'sms_manual_forbidden','message'=>'ارسال دستی و کمپین فقط برای مدیر مجاز است'],403);
    }
    $standardTest = $testMode === 'standard' && in_array($event, ['manual', ...$consentEvents], true) && $bodyId === '';
    if ($testMode !== '' && !$standardTest) {
        json_response(['ok'=>false,'error'=>'invalid_sms_test_mode','message'=>'حالت تست فقط برای ارسال دستی از خط اختصاصی عادی مجاز است'],422);
    }
    if (!preg_match('/^\\+?[0-9]{10,15}$/D', $to)) {
        json_response(['ok'=>false,'error'=>'invalid_sms_recipient','message'=>'شماره موبایل معتبر نیست'],422);
    }
    if (in_array($event, $consentEvents, true)) {
        if ($customerId === '' || strlen($customerId) > 100 || !preg_match('/^[A-Za-z0-9_-]+$/D', $customerId)) {
            json_response(['ok'=>false,'error'=>'sms_consent_customer_required','message'=>'برای ارسال تبلیغاتی باید مشتری مشخص باشد'],422);
        }
        $consentStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource='customers' AND id=? LIMIT 1");
        $consentStmt->execute([$customerId]);
        $customerRaw = $consentStmt->fetchColumn();
        $customer = is_string($customerRaw) ? json_decode($customerRaw, true) : null;
        $customerPhone = is_array($customer) ? threefood_normalize_iran_mobile((string)($customer['phone'] ?? '')) : null;
        $targetPhone = threefood_normalize_iran_mobile($to);
        if (!is_array($customer) || ($customer['smsConsent'] ?? false) !== true || $customerPhone === null || $customerPhone !== $targetPhone) {
            json_response(['ok'=>false,'error'=>'sms_consent_not_granted','message'=>'رضایت پیامکی معتبر برای این شماره مشتری ثبت نشده است؛ ارسال انجام نشد'],403);
        }
    }
    // Order-status notifications must never fall back to free-text/ordinary SMS.
    if (in_array($event, $statusEvents, true)) {
        if ($bodyId === '') {
            json_response(['ok'=>false,'error'=>'service_template_required','message'=>'برای پیامک وضعیت سفارش، الگوی خدماتی تأییدشده باید تنظیم شود؛ ارسال متن آزاد مجاز نیست'],422);
        }
        $templateStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource='templates' AND id=? LIMIT 1");
        $templateStmt->execute([$event]);
        $templateRaw = $templateStmt->fetchColumn();
        $savedTemplate = is_string($templateRaw) ? json_decode($templateRaw, true) : null;
        $savedVariables = is_array($savedTemplate) && is_array($savedTemplate['variables'] ?? null) ? $savedTemplate['variables'] : [];
        if (!is_array($savedTemplate) || empty($savedTemplate['enabled']) ||
            trim((string)($savedTemplate['bodyId'] ?? '')) !== $bodyId ||
            count($savedVariables) !== (is_array($variables) ? count($variables) : -1)) {
            json_response(['ok'=>false,'error'=>'status_template_mismatch','message'=>'الگوی فعال این وضعیت با شناسه یا تعداد متغیرهای ارسالی مطابقت ندارد؛ ارسال انجام نشد'],409);
        }
    }
    // SmartSMS REST requires the approved opt-out suffix at the end of ordinary messages.
    if ($bodyId === '' && $message !== '' && !preg_match('/لغو11$/u', rtrim($message))) {
        $message = rtrim($message) . ' لغو11';
    }
    if ($bodyId === '' && ($message === '' || utf8_length($message)>1000)) {
        json_response(['ok'=>false,'error'=>'invalid_sms','message'=>'متن پیامک معتبر نیست'],422);
    }
    $gateway = threefood_sms_gateway_read($pdo, $config['sms'] ?? [], (string)($config['app_key'] ?? ''));
    $username = trim((string)($gateway['username'] ?? ''));
    $apiKey = trim((string)($gateway['apiKey'] ?? ''));
    $sender = trim((string)($gateway['sender'] ?? ''));
    if (empty($gateway['enabled']) || $username === '' || ($standardTest ? ($sender === '' || $apiKey === '') : ($bodyId !== '' ? $apiKey === '' : ($sender === '' || ($apiKey === ''))))) {
        json_response(['ok'=>false,'error'=>'sms_not_configured','message'=>'تنظیمات سرویس پیامک کامل نیست؛ برای الگوی خدماتی نام کاربری و API Key لازم است'],503);
    }
    if ($bodyId !== '') {
        if (!preg_match('/^[0-9]{1,12}$/D', $bodyId) || !is_array($variables) || count($variables)>20) {
            json_response(['ok'=>false,'error'=>'invalid_service_template','message'=>'شناسه الگوی خدماتی یا فهرست متغیرها معتبر نیست'],422);
        }
        foreach ($variables as $value) {
            if (!is_scalar($value) || utf8_length((string)$value)>1000 || str_contains((string)$value, ';')) {
                json_response(['ok'=>false,'error'=>'invalid_service_variables','message'=>'هر متغیر باید مقدار متنی معتبر و بدون جداکننده سمی‌کالن داشته باشد'],422);
            }
        }
        // National Payamak BaseServiceNumber: one recipient; ordered variables separated by semicolons.
        $endpoint = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
        $fields = ['username'=>$username,'password'=>$apiKey,'to'=>$to,'text'=>implode(';',array_map('strval',$variables)),'bodyId'=>$bodyId];
    } elseif ($standardTest) {
        // Settings test is deliberately pinned to the customer's ordinary dedicated sender line.
        $endpoint = 'https://rest.payamak-panel.com/api/SmartSMS/Send';
        $fields = ['username'=>$username,'password'=>$apiKey,'to'=>$to,'from'=>$sender,'text'=>$message];
        if ($fromSupportOne !== '') $fields['fromSupportOne'] = $fromSupportOne;
        if ($fromSupportTwo !== '') $fields['fromSupportTwo'] = $fromSupportTwo;
    } else {
        $endpoint = 'https://rest.payamak-panel.com/api/SmartSMS/Send';
        $fields = ['username'=>$username,'password'=>$apiKey,'to'=>$to,'from'=>$sender,'text'=>$message];
        if ($fromSupportOne !== '') $fields['fromSupportOne'] = $fromSupportOne;
        if ($fromSupportTwo !== '') $fields['fromSupportTwo'] = $fromSupportTwo;
    }
    // SmartSMS REST endpoints require JSON. BaseServiceNumber follows the
    // form-urlencoded contract shown in the provider's PHP sample archive.
    $isSmartSms = $bodyId === '';
    $requestBody = $isSmartSms
        ? json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        : http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    $contentType = $isSmartSms ? 'application/json' : 'application/x-www-form-urlencoded';
    try {
        $httpStatus = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $requestBody,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Content-Type: ' . $contentType, 'Accept: application/json'],
            ]);
            $raw = curl_exec($ch);
            $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($raw === false) throw new RuntimeException('SMS provider cURL request failed: ' . substr($curlError, 0, 120));
        } else {
            $context = stream_context_create(['http'=>[
                'method'=>'POST',
                'header'=>"Content-Type: " . $contentType . "\r\nAccept: application/json\r\n",
                'content'=>$requestBody,
                'timeout'=>20,
                'ignore_errors'=>true,
            ],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
            $raw = file_get_contents($endpoint, false, $context);
            if ($raw === false) throw new RuntimeException('SMS provider stream request failed');
            $statusLine = $http_response_header[0] ?? '';
            $httpStatus = preg_match('/\\s([0-9]{3})\\s/', $statusLine, $statusMatch) === 1 ? (int)$statusMatch[1] : 0;
        }
        $httpOk = $httpStatus >= 200 && $httpStatus < 300;
        $rawValue = trim((string)$raw);
        $accepted = false;
        if ($httpOk && $bodyId !== '') {
            $decoded = json_decode($rawValue, true);
            $value = is_array($decoded) ? trim((string)($decoded['Value'] ?? '')) : '';
            $retStatus = is_array($decoded) ? (int)($decoded['RetStatus'] ?? 0) : 0;
            $strStatus = is_array($decoded) ? strtolower(trim((string)($decoded['StrRetStatus'] ?? ''))) : '';
            // Docs: RetStatus=1, StrRetStatus=Ok and Value is a numeric record ID > 15 digits.
            $accepted = $retStatus === 1 && $strStatus === 'ok' && ctype_digit($value) && strlen($value)>15;
        } elseif ($httpOk) {
            $decoded = json_decode($rawValue, true);
            $value = is_array($decoded) ? trim((string)($decoded['Value'] ?? '')) : '';
            $retStatus = is_array($decoded) ? (int)($decoded['RetStatus'] ?? 0) : 0;
            $strStatus = is_array($decoded) ? strtolower(trim((string)($decoded['StrRetStatus'] ?? ''))) : '';
            // SmartSMS REST docs: accepted requests return RetStatus=1, StrRetStatus=Ok and a non-empty Value ID.
            $accepted = $retStatus === 1 && $strStatus === 'ok' && $value !== '';
        }
        audit($pdo, (int)$actor['id'], 'sms_sent', 'sms', null, ['to'=>$to,'ok'=>$accepted,'mode'=>$bodyId!==''?'shared_service':($standardTest?'standard_test':'standard'),'body_id'=>$bodyId!==''?$bodyId:null,'event'=>$event,'customer_id'=>in_array($event,$consentEvents,true)?$customerId:null]);
        json_response(['ok'=>true,'sent'=>$accepted,'detail'=>$accepted?'پذیرش درخواست ارسال توسط سرویس ثبت شد':('پاسخ سرویس: '.substr($rawValue,0,180)),'providerResponse'=>$rawValue,'effectiveText'=>$bodyId===''?$message:null,'httpStatus'=>$httpStatus,'providerEndpoint'=>$bodyId!==''?'BaseServiceNumber':'SmartSMS/Send','mode'=>$bodyId!==''?'shared_service':'standard','bodyId'=>$bodyId!==''?$bodyId:null,'variableCount'=>count($variables)]);
    } catch (Throwable $e) {
        error_log('[PersiaCoder POS] SMS provider request failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'sms_provider_unavailable','message'=>'ارتباط با سرویس پیامک برقرار نشد؛ وضعیت درخواست نامشخص است و ارسال مجدد خودکار انجام نشد'],502);
    }
}
